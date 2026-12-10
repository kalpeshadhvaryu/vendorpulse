<?php

namespace App\Services;

use App\Models\MonitoringCheck;
use App\Models\MonitoringLog;
use App\Models\Organization;
use App\Models\User;
use App\Models\Vendor;
use App\Repositories\Contracts\MonitoringCheckRepositoryInterface;
use App\Services\Organization\OrganizationDomainAccess;
use App\SiteMonitoring\Enums\MonitoringLogStatus;
use App\Support\Organization\CurrentOrganization;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class MonitoringCheckService
{
    public function __construct(
        protected MonitoringCheckRepositoryInterface $monitoringChecks,
        protected CurrentOrganization $currentOrganization,
        protected OrganizationDomainAccess $domainAccess,
    ) {}

    /**
     * @param  array{search?: string, type?: string}  $filters
     */
    public function paginate(int $perPage = 15, array $filters = []): LengthAwarePaginator
    {
        return $this->monitoringChecks->paginate($perPage, $filters);
    }

    /**
        * @param  array{search?: string, downtime_only?: bool, status?: string, from?: Carbon, to?: Carbon}  $filters
     * @return LengthAwarePaginator<int, MonitoringLog>
     */
    public function paginateLogs(MonitoringCheck $monitoringCheck, int $perPage = 30, array $filters = []): LengthAwarePaginator
    {
        return $this->monitoringChecks->paginateLogsForCheck($monitoringCheck, $perPage, $filters);
    }

    /**
     * Time-weighted durations from probe timestamps in [effective_from, to].
     *
     * The requested window is clamped so it does not start before the check existed (avoids huge "unknown" spans).
     * With no log before the effective window, time until the first in-window probe is treated as **ok** (assume
     * service was up until the first measurement). If there are no probes in the window at all, the whole span is
     * **unknown** and uptime_ratio is null.
     *
     * "Up" = ok; "down" = failed + error; degraded and skipped tracked separately.
     *
     * @return array{
     *     window_from: string,
     *     window_to: string,
     *     log_count_in_window: int,
     *     probe_counts: array<string, int>,
     *     duration_seconds: array{up: int, down: int, degraded: int, skipped: int, unknown: int},
     *     window_span_seconds: int,
     *     uptime_ratio: float|null,
     *     downtime_incidents: int
     * }
     */
    public function summarizeLogsWindow(MonitoringCheck $check, Carbon $from, Carbon $to): array
    {
        $from = $from->copy();
        $to = $to->copy();

        $checkCreated = $check->created_at?->copy() ?? $from->copy();
        $effectiveFrom = $from->copy();
        if ($effectiveFrom->lt($checkCreated)) {
            $effectiveFrom = $checkCreated->copy();
        }

        if ($effectiveFrom->greaterThan($to)) {
            return $this->emptyLogSummary($from, $to);
        }

        $logs = $this->monitoringChecks->logsBetween($check, $effectiveFrom, $to, 10000);
        $prev = $this->monitoringChecks->latestLogBefore($check, $effectiveFrom);

        $probeCounts = [
            'ok' => 0,
            'failed' => 0,
            'error' => 0,
            'degraded' => 0,
            'skipped' => 0,
        ];

        foreach ($logs as $log) {
            $k = $this->logStatusString($log);
            if (isset($probeCounts[$k])) {
                $probeCounts[$k]++;
            }
        }

        $durations = [
            'up' => 0,
            'down' => 0,
            'degraded' => 0,
            'skipped' => 0,
            'unknown' => 0,
        ];

        $windowSpan = max(0, $effectiveFrom->diffInSeconds($to));

        if ($logs->isEmpty()) {
            $this->addDurationForState('unknown', $windowSpan, $durations);

            return [
                'window_from' => $effectiveFrom->toIso8601String(),
                'window_to' => $to->toIso8601String(),
                'window_span_seconds' => $windowSpan,
                'log_count_in_window' => 0,
                'probe_counts' => $probeCounts,
                'duration_seconds' => $durations,
                'uptime_ratio' => null,
                'downtime_incidents' => 0,
            ];
        }

        $state = $prev !== null ? $this->logStatusString($prev) : 'ok';
        $cursor = $effectiveFrom->copy();

        foreach ($logs as $log) {
            /** @var Carbon $t */
            $t = $log->created_at;
            if ($t < $cursor) {
                continue;
            }
            if ($t > $to) {
                break;
            }
            $segmentSeconds = max(0, $cursor->diffInSeconds($t));
            $this->addDurationForState($state, $segmentSeconds, $durations);
            $state = $this->logStatusString($log);
            $cursor = $t->copy();
        }

        $tailSeconds = max(0, $cursor->diffInSeconds($to));
        $this->addDurationForState($state, $tailSeconds, $durations);

        $denom = $durations['up'] + $durations['down'] + $durations['degraded'];
        $uptimeRatio = $denom > 0 ? round($durations['up'] / $denom, 4) : null;

        $downtimeIncidents = $logs->filter(function (MonitoringLog $log): bool {
            $s = $this->logStatusString($log);

            return in_array($s, ['failed', 'error'], true);
        })->count();

        return [
            'window_from' => $effectiveFrom->toIso8601String(),
            'window_to' => $to->toIso8601String(),
            'window_span_seconds' => $windowSpan,
            'log_count_in_window' => $logs->count(),
            'probe_counts' => $probeCounts,
            'duration_seconds' => $durations,
            'uptime_ratio' => $uptimeRatio,
            'downtime_incidents' => $downtimeIncidents,
        ];
    }

    /**
     * @return array{
     *   window_from: string,
     *   window_to: string,
     *   sample_count: int,
     *   metrics: array<string, array{avg: float|null, min: float|null, max: float|null, latest: float|null}>
     * }
     */
    public function summarizeServerMetrics(MonitoringCheck $check, Carbon $from, Carbon $to): array
    {
        $logs = $this->monitoringChecks->logsBetween(
            $check,
            $from,
            $to,
            10000,
            ['id', 'created_at', 'meta'],
        );

        $keys = [
            'load_1m',
            'load_5m',
            'load_15m',
            'cpu_percent',
            'memory_used_percent',
            'disk_used_percent',
            'bandwidth_used_bytes',
            'process_count',
        ];

        $bucket = [];
        foreach ($keys as $key) {
            $bucket[$key] = [];
        }

        foreach ($logs as $log) {
            foreach ($keys as $key) {
                $value = data_get($log->meta, 'metrics.'.$key);
                if (is_numeric($value)) {
                    $bucket[$key][] = (float) $value;
                }
            }
        }

        $metrics = [];
        foreach ($keys as $key) {
            $values = $bucket[$key];
            if ($values === []) {
                $metrics[$key] = [
                    'avg' => null,
                    'min' => null,
                    'max' => null,
                    'latest' => null,
                ];
                continue;
            }

            $metrics[$key] = [
                'avg' => round(array_sum($values) / count($values), 2),
                'min' => round(min($values), 2),
                'max' => round(max($values), 2),
                'latest' => round((float) end($values), 2),
            ];
        }

        return [
            'window_from' => $from->toIso8601String(),
            'window_to' => $to->toIso8601String(),
            'sample_count' => $logs->count(),
            'metrics' => $metrics,
        ];
    }

    /**
     * @return array{
     *     window_from: string,
     *     window_to: string,
     *     log_count_in_window: int,
     *     probe_counts: array<string, int>,
     *     duration_seconds: array{up: int, down: int, degraded: int, skipped: int, unknown: int},
     *     window_span_seconds: int,
     *     uptime_ratio: float|null,
     *     downtime_incidents: int
     * }
     */
    private function emptyLogSummary(Carbon $from, Carbon $to): array
    {
        $span = max(0, $from->diffInSeconds($to));

        return [
            'window_from' => $from->toIso8601String(),
            'window_to' => $to->toIso8601String(),
            'window_span_seconds' => $span,
            'log_count_in_window' => 0,
            'probe_counts' => [
                'ok' => 0,
                'failed' => 0,
                'error' => 0,
                'degraded' => 0,
                'skipped' => 0,
            ],
            'duration_seconds' => [
                'up' => 0,
                'down' => 0,
                'degraded' => 0,
                'skipped' => 0,
                'unknown' => $span,
            ],
            'uptime_ratio' => null,
            'downtime_incidents' => 0,
        ];
    }

    private function logStatusString(MonitoringLog $log): string
    {
        $s = $log->status;

        return $s instanceof MonitoringLogStatus ? $s->value : (string) $s;
    }

    /**
     * @param  array{up: int, down: int, degraded: int, skipped: int, unknown: int}  $durations
     */
    private function addDurationForState(string $state, int $seconds, array &$durations): void
    {
        if ($seconds <= 0) {
            return;
        }

        match ($state) {
            'ok' => $durations['up'] += $seconds,
            'failed', 'error' => $durations['down'] += $seconds,
            'degraded' => $durations['degraded'] += $seconds,
            'skipped' => $durations['skipped'] += $seconds,
            default => $durations['unknown'] += $seconds,
        };
    }

    public function find(string $id): ?MonitoringCheck
    {
        return $this->monitoringChecks->find($id);
    }

    public function create(array $data, User $actor): MonitoringCheck
    {
        $resolution = $this->resolveOrganizationContext($data, $actor);
        $organizationId = $resolution['organization_id'];

        if ($this->shouldLogOrganizationFallback($resolution['source'])) {
            Log::notice('Monitoring check create used organization fallback resolution.', [
                'actor_id' => $actor->id,
                'organization_id' => $organizationId,
                'source' => $resolution['source'],
                'environment' => app()->environment(),
            ]);
        }

        if (! $organizationId) {
            Log::warning('Monitoring check create failed due to unresolved organization context.', [
                'actor_id' => $actor->id,
                'source' => $resolution['source'],
                'environment' => app()->environment(),
            ]);

            throw ValidationException::withMessages([
                'organization_id' => 'Unable to resolve organization context. Select an organization and try again.',
            ]);
        }

        $data['organization_id'] = $organizationId;
        $data['vendor_id'] = $this->resolveVendorId($data, $organizationId);
        $data['created_by'] = $actor->id;
        $data['updated_by'] = $actor->id;

        $this->assertDomainAccessForCheckPayload($actor, $organizationId, $data);

        $interval = max(60, (int) ($data['interval_seconds'] ?? 300));
        $data['interval_seconds'] = $interval;
        if (empty($data['next_run_at'])) {
            $data['next_run_at'] = now()->addSeconds($interval);
        }

        return $this->monitoringChecks->create($data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{organization_id: ?string, source: string}
     */
    private function resolveOrganizationContext(array $data, User $actor): array
    {
        if (! empty($data['organization_id'])) {
            return [
                'organization_id' => (string) $data['organization_id'],
                'source' => 'payload',
            ];
        }

        $current = $this->currentOrganization->id();
        if ($current) {
            return [
                'organization_id' => $current,
                'source' => 'current_context',
            ];
        }

        if (! empty($actor->default_organization_id)) {
            return [
                'organization_id' => (string) $actor->default_organization_id,
                'source' => 'user_default',
            ];
        }

        $firstMembershipId = $actor->organizations()
            ->orderBy('organizations.created_at')
            ->value('organizations.id');

        if (is_string($firstMembershipId) && $firstMembershipId !== '') {
            return [
                'organization_id' => $firstMembershipId,
                'source' => 'membership_first',
            ];
        }

        // Local/dev safety net only: pick the first available organization to avoid null insert crashes.
        if (app()->environment(['local', 'testing'])) {
            $fallback = Organization::query()->orderBy('created_at')->value('id');

            return [
                'organization_id' => is_string($fallback) && $fallback !== '' ? $fallback : null,
                'source' => 'dev_database_fallback',
            ];
        }

        return [
            'organization_id' => null,
            'source' => 'unresolved',
        ];
    }

    private function shouldLogOrganizationFallback(string $source): bool
    {
        return in_array($source, ['user_default', 'membership_first', 'dev_database_fallback'], true);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveVendorId(array $data, string $organizationId): ?string
    {
        $incoming = $data['vendor_id'] ?? null;
        if (is_string($incoming) && trim($incoming) !== '') {
            return $incoming;
        }

        // Keep vendor optional by default. If exactly one vendor exists in this org,
        // use it as a safe convenience fallback.
        $candidateVendorIds = Vendor::query()
            ->where('company_id', $organizationId)
            ->limit(2)
            ->pluck('id');

        if ($candidateVendorIds->count() === 1) {
            $id = $candidateVendorIds->first();

            return is_string($id) && $id !== '' ? $id : null;
        }

        return null;
    }

    public function update(MonitoringCheck $monitoringCheck, array $data, User $actor): MonitoringCheck
    {
        $data['updated_by'] = $actor->id;

        $merged = array_merge($monitoringCheck->toArray(), $data);
        if (array_key_exists('configuration', $data)) {
            $merged['configuration'] = $data['configuration'];
        } else {
            $merged['configuration'] = $monitoringCheck->configuration;
        }
        $this->assertDomainAccessForCheckPayload(
            $actor,
            (string) $monitoringCheck->organization_id,
            $merged,
        );

        $refreshOnUpdateFields = ['endpoint', 'type', 'configuration', 'enabled', 'interval_seconds'];
        foreach ($refreshOnUpdateFields as $field) {
            if (array_key_exists($field, $data)) {
                // Re-run soon after material changes so status reflects edits quickly.
                $data['next_run_at'] = now();
                break;
            }
        }

        return $this->monitoringChecks->update($monitoringCheck, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertDomainAccessForCheckPayload(User $actor, string $organizationId, array $data): void
    {
        $targets = [];
        if (! empty($data['endpoint'])) {
            $targets[] = (string) $data['endpoint'];
        }

        $configuration = $data['configuration'] ?? null;
        if (is_array($configuration)) {
            foreach (['hostname', 'api_base_url', 'url', 'domain'] as $key) {
                if (! empty($configuration[$key]) && is_string($configuration[$key])) {
                    $targets[] = $configuration[$key];
                }
            }
        }

        // Prefer validating real hostnames; ignore pure IP fields so mixed
        // domain+IP server checks are not rejected as "IP targets".
        $hostnameTargets = [];
        foreach ($targets as $target) {
            $host = $this->domainAccess->extractHost($target);
            if ($host === null) {
                continue;
            }
            if (filter_var($host, FILTER_VALIDATE_IP)) {
                continue;
            }
            $hostnameTargets[] = $target;
        }

        if ($hostnameTargets === []) {
            return;
        }

        $this->domainAccess->assertCanUseTargets($actor, $organizationId, $hostnameTargets, 'endpoint');
    }

    public function delete(MonitoringCheck $monitoringCheck): bool
    {
        return $this->monitoringChecks->delete($monitoringCheck);
    }

    /**
     * Preview how many monitoring_logs exist / would be deleted.
     *
     * @return array{
     *   scope: string,
     *   organization_id: string,
     *   check_id: ?string,
     *   check_name: ?string,
     *   total_logs: int,
     *   will_delete: int,
     *   will_keep: int,
     *   older_than_days: ?int,
     *   cutoff_at: ?string,
     *   oldest_at: ?string,
     *   newest_at: ?string,
     *   retention_days_config: int
     * }
     */
    public function previewLogFlush(?MonitoringCheck $check, ?int $olderThanDays): array
    {
        [$organizationId, $base] = $this->logFlushBaseQuery($check);
        $total = (clone $base)->count();
        $oldest = (clone $base)->min('created_at');
        $newest = (clone $base)->max('created_at');

        $deleteQuery = clone $base;
        $cutoff = null;
        if ($olderThanDays !== null) {
            if ($olderThanDays < 1) {
                throw ValidationException::withMessages([
                    'older_than_days' => 'older_than_days must be at least 1, or omitted to clear all logs.',
                ]);
            }
            $cutoff = now()->subDays($olderThanDays);
            $deleteQuery->where('created_at', '<', $cutoff);
        }

        $willDelete = (clone $deleteQuery)->count();

        return [
            'scope' => $check ? 'check' : 'organization',
            'organization_id' => $organizationId,
            'check_id' => $check?->id,
            'check_name' => $check?->name,
            'total_logs' => $total,
            'will_delete' => $willDelete,
            'will_keep' => max(0, $total - $willDelete),
            'older_than_days' => $olderThanDays,
            'cutoff_at' => $cutoff?->toIso8601String(),
            'oldest_at' => $oldest ? Carbon::parse($oldest)->toIso8601String() : null,
            'newest_at' => $newest ? Carbon::parse($newest)->toIso8601String() : null,
            'retention_days_config' => (int) config('site-monitoring.log_retention_days', 90),
        ];
    }

    /**
     * Delete monitoring_logs for one check or the active organization.
     *
     * @return array{deleted: int, preview: array<string, mixed>}
     */
    public function flushLogs(?MonitoringCheck $check, ?int $olderThanDays, int $chunk = 1000): array
    {
        $preview = $this->previewLogFlush($check, $olderThanDays);
        if ($preview['will_delete'] === 0) {
            return ['deleted' => 0, 'preview' => $preview];
        }

        [, $base] = $this->logFlushBaseQuery($check);
        if ($olderThanDays !== null) {
            $base->where('created_at', '<', now()->subDays($olderThanDays));
        }

        $chunk = max(1, $chunk);
        $deleted = 0;

        while (true) {
            $ids = (clone $base)
                ->orderBy('created_at')
                ->limit($chunk)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $deleted += MonitoringLog::query()->whereIn('id', $ids)->delete();
        }

        $previewAfter = $this->previewLogFlush($check, $olderThanDays);
        $preview['will_delete'] = 0;
        $preview['will_keep'] = $previewAfter['total_logs'];
        $preview['total_logs'] = $previewAfter['total_logs'];
        $preview['oldest_at'] = $previewAfter['oldest_at'];
        $preview['newest_at'] = $previewAfter['newest_at'];

        return ['deleted' => $deleted, 'preview' => $preview];
    }

    /**
     * @return array{0: string, 1: \Illuminate\Database\Eloquent\Builder<\App\Models\MonitoringLog>}
     */
    private function logFlushBaseQuery(?MonitoringCheck $check): array
    {
        if ($check) {
            return [
                (string) $check->organization_id,
                MonitoringLog::query()->where('monitoring_check_id', $check->id),
            ];
        }

        $organizationId = $this->currentOrganization->id();
        if (! $organizationId) {
            throw ValidationException::withMessages([
                'organization' => 'Select an organization first to clear organization-wide monitoring history.',
            ]);
        }

        return [
            (string) $organizationId,
            MonitoringLog::query()->where('organization_id', $organizationId),
        ];
    }
}
