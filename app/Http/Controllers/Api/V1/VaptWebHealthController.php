<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\Vapt\RunUrlCheckerRequest;
use App\Http\Requests\Api\V1\Vapt\RunDnsCheckRequest;
use App\Http\Requests\Api\V1\Vapt\RunPortCheckerRequest;
use App\Http\Requests\Api\V1\Vapt\RunSecurityAuditRequest;
use App\Http\Requests\Api\V1\Vapt\RunWebsiteSpeedtestRequest;
use App\Models\WebsiteSpeedtestRun;
use App\Services\Organization\OrganizationDomainAccess;
use App\Services\Vapt\DnsCheckService;
use App\Services\Vapt\PortCheckerService;
use App\Services\Vapt\SecurityAuditService;
use App\Services\Vapt\UrlCheckerService;
use App\Services\Vapt\WebsiteSpeedtestService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VaptWebHealthController extends BaseApiController
{
    public function __construct(
        private readonly UrlCheckerService $urlChecker,
        private readonly WebsiteSpeedtestService $websiteSpeedtest,
        private readonly DnsCheckService $dnsCheck,
        private readonly PortCheckerService $portChecker,
        private readonly SecurityAuditService $securityAudit,
        private readonly OrganizationDomainAccess $domainAccess,
    ) {}

    public function urlChecker(RunUrlCheckerRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $targetUrl = (string) ($validated['target_url'] ?? '');
        $mode = (string) ($validated['mode'] ?? 'quick');
        $this->assertOrgDomainAccess($request, $targetUrl, 'target_url');

        if ($mode === 'site_crawl') {
            $report = $this->urlChecker->crawlSite(
                $targetUrl,
                (int) ($validated['max_pages'] ?? 50),
                (int) ($validated['max_depth'] ?? 3),
                (int) ($validated['max_total_links'] ?? 500),
            );
        } else {
            $report = $this->urlChecker->scan(
                $targetUrl,
                (int) ($validated['max_links'] ?? 200),
            );
        }

        return ApiResponse::success($report, 'URL checker report generated.');
    }

    public function websiteSpeedtest(RunWebsiteSpeedtestRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $targetUrl = (string) ($validated['target_url'] ?? '');
        $timeoutSeconds = (int) ($validated['timeout_seconds'] ?? 20);
        $organizationId = $this->organizationIdOrNull();
        $this->assertOrgDomainAccess($request, $targetUrl, 'target_url');

        $report = $this->websiteSpeedtest->run($targetUrl, $timeoutSeconds);

        $resolvedTargetUrl = (string) ($report['final_url'] ?? $report['target_url'] ?? $targetUrl);
        $shouldPersist = $organizationId
            ? $this->domainAccess->organizationOwnsUrl($organizationId, $resolvedTargetUrl)
            : false;

        if ($shouldPersist) {
            $run = WebsiteSpeedtestRun::query()->create([
                'organization_id' => $organizationId,
                'created_by' => $request->user()?->id,
                'target_url' => $report['target_url'] ?? $targetUrl,
                'checked_from' => $report['checked_from'] ?? null,
                'final_url' => $report['final_url'] ?? null,
                'status_code' => $report['status_code'] ?? null,
                'success' => (bool) ($report['success'] ?? false),
                'error' => $report['error'] ?? null,
                'timeout_seconds' => $report['timeout_seconds'] ?? $timeoutSeconds,
                'total_time_ms' => $report['metrics']['total_time_ms'] ?? null,
                'ttfb_ms' => $report['metrics']['ttfb_ms'] ?? null,
                'dns_lookup_ms' => $report['metrics']['dns_lookup_ms'] ?? null,
                'tcp_connect_ms' => $report['metrics']['tcp_connect_ms'] ?? null,
                'tls_handshake_ms' => $report['metrics']['tls_handshake_ms'] ?? null,
                'redirect_time_ms' => $report['metrics']['redirect_time_ms'] ?? null,
                'download_speed_kbps' => $report['metrics']['download_speed_kbps'] ?? null,
                'downloaded_bytes' => $report['metrics']['downloaded_bytes'] ?? null,
                'metrics' => $report['metrics'] ?? null,
                'tested_at' => $report['tested_at'] ?? now(),
            ]);

            $report['run_id'] = $run->id;
            $report['persisted'] = true;
            $report['persistence_note'] = 'Saved to organization history.';
        } else {
            $report['run_id'] = null;
            $report['persisted'] = false;
            $report['persistence_note'] = $organizationId
                ? 'Domain is not mapped to this organization, so this result was not saved.'
                : 'No organization selected. Speedtest ran live, but this result was not saved.';
        }

        return ApiResponse::success($report, 'Website speedtest report generated.');
    }

    public function dnsCheck(RunDnsCheckRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $target = (string) ($validated['target'] ?? '');
        $this->assertOrgDomainAccess($request, $target, 'target');

        $report = $this->dnsCheck->scan($target, $validated['dkim_selector'] ?? null);

        return ApiResponse::success($report, 'DNS check report generated.');
    }

    public function securityAudit(RunSecurityAuditRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $targetUrl = (string) ($validated['target_url'] ?? '');
        $depth = (string) ($validated['depth'] ?? 'standard');
        $this->assertOrgDomainAccess($request, $targetUrl, 'target_url');

        $report = $this->securityAudit->audit($targetUrl, $depth);

        return ApiResponse::success($report, 'Security audit report generated.');
    }

    public function portChecker(RunPortCheckerRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $target = (string) ($validated['target'] ?? '');
        $mode = (string) ($validated['mode'] ?? 'quick');
        $customPorts = isset($validated['custom_ports']) ? (string) $validated['custom_ports'] : null;
        $timeoutMs = (int) ($validated['timeout_ms'] ?? 1500);
        $this->assertOrgDomainAccess($request, $target, 'target');

        $report = $this->portChecker->scan($target, $mode, $customPorts, $timeoutMs);

        return ApiResponse::success($report, 'Port checker report generated.');
    }

    private function assertOrgDomainAccess(Request $request, string $target, string $field): void
    {
        $actor = $request->user();
        if (! $actor) {
            return;
        }

        $this->domainAccess->assertCanUseTarget($actor, $this->organizationIdOrNull(), $target, $field);
    }

    public function websiteSpeedtestRuns(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'target_url' => ['sometimes', 'string', 'max:2048'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'all_organizations' => ['sometimes', 'boolean'],
        ]);

        $limit = (int) ($validated['limit'] ?? 50);
        $allOrganizations = (bool) ($validated['all_organizations'] ?? false);
        $currentOrganizationId = $this->organizationIdOrNull();
        $isAdmin = $request->user()?->isAdmin() === true;

        $query = WebsiteSpeedtestRun::query()
            ->with('organization:id,name')
            ->orderByDesc('tested_at')
            ->orderByDesc('created_at');

        if ($allOrganizations) {
            // Admin-only global read mode; stays read-only and does not affect write paths.
            if (! $isAdmin || $currentOrganizationId !== null) {
                return ApiResponse::error('All organizations history is available only in global admin mode.', 403);
            }
        } else {
            if (! $currentOrganizationId) {
                return ApiResponse::error(
                    'Organization context is required. Select an organization or use all_organizations=1 as global admin.',
                    422
                );
            }

            $query->where('organization_id', $currentOrganizationId);
        }

        if (! empty($validated['target_url'])) {
            $query->where('target_url', (string) $validated['target_url']);
        }

        $rows = $query->limit($limit)->get()->map(function (WebsiteSpeedtestRun $run): array {
            $data = $run->toArray();
            $data['organization_name'] = $run->organization?->name;

            return $data;
        });

        return ApiResponse::success($rows);
    }
}
