<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\SeoKeywords\StoreSeoKeywordRequest;
use App\Http\Requests\Api\V1\SeoKeywords\UpdateSeoKeywordRequest;
use App\Models\SeoKeyword;
use App\Services\MarketingSeo\KeywordDiscoveryService;
use App\Services\MarketingSeo\KeywordRankCheckService;
use App\Services\Organization\OrganizationDomainAccess;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class SeoKeywordController extends BaseApiController
{
    public function __construct(
        private readonly KeywordRankCheckService $checks,
        private readonly KeywordDiscoveryService $discovery,
        private readonly OrganizationDomainAccess $domainAccess,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $organizationId = $this->organizationId();

        $query = SeoKeyword::query()
            ->where('organization_id', $organizationId)
            ->orderByRaw("case priority when 'high' then 0 when 'medium' then 1 else 2 end")
            ->orderBy('phrase');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($priority = $request->query('priority')) {
            $query->where('priority', $priority);
        }
        if ($search = trim((string) $request->query('q', ''))) {
            $query->where('phrase', 'ilike', '%'.$search.'%');
        }

        $items = $query->limit(500)->get()->map(fn (SeoKeyword $keyword) => $this->present($keyword));

        return ApiResponse::success([
            'provider' => $this->checks->providerName(),
            'provider_configured' => $this->checks->isProviderConfigured(),
            'items' => $items,
        ]);
    }

    public function store(StoreSeoKeywordRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $organizationId = $this->organizationId();
        $actor = $request->user();
        if ($actor && ! empty($validated['target_url'])) {
            $this->domainAccess->assertCanUseTarget($actor, $organizationId, (string) $validated['target_url'], 'target_url');
        }
        $domain = $this->checks->domainFromUrl($validated['target_url'] ?? null);

        $keyword = SeoKeyword::query()->create([
            ...$validated,
            'organization_id' => $organizationId,
            'created_by' => $request->user()?->id,
            'target_domain' => $domain,
            'next_check_at' => now(),
        ]);

        return ApiResponse::success($this->present($keyword), 'Keyword added.', Response::HTTP_CREATED);
    }

    public function show(SeoKeyword $seoKeyword): JsonResponse
    {
        $this->assertOrg($seoKeyword);

        $checks = $seoKeyword->checks()
            ->orderByDesc('checked_at')
            ->limit(60)
            ->get();

        return ApiResponse::success([
            'keyword' => $this->present($seoKeyword),
            'checks' => $checks,
            'provider' => $this->checks->providerName(),
            'provider_configured' => $this->checks->isProviderConfigured(),
        ]);
    }

    public function update(UpdateSeoKeywordRequest $request, SeoKeyword $seoKeyword): JsonResponse
    {
        $this->assertOrg($seoKeyword);
        $validated = $request->validated();

        if (array_key_exists('target_url', $validated)) {
            $actor = $request->user();
            if ($actor && is_string($validated['target_url']) && $validated['target_url'] !== '') {
                $this->domainAccess->assertCanUseTarget(
                    $actor,
                    (string) $seoKeyword->organization_id,
                    $validated['target_url'],
                    'target_url',
                );
            }
            $validated['target_domain'] = $this->checks->domainFromUrl($validated['target_url']);
        }

        $seoKeyword->update($validated);

        return ApiResponse::success($this->present($seoKeyword->fresh()), 'Keyword updated.');
    }

    public function destroy(SeoKeyword $seoKeyword): JsonResponse
    {
        $this->assertOrg($seoKeyword);
        $seoKeyword->delete();

        return ApiResponse::success(null, 'Keyword deleted.');
    }

    public function check(SeoKeyword $seoKeyword): JsonResponse
    {
        $this->assertOrg($seoKeyword);

        $result = $this->checks->check($seoKeyword, 'manual');

        return ApiResponse::success([
            'keyword' => $this->present($result['keyword']),
            'check' => $result['check'],
            'provider_configured' => $this->checks->isProviderConfigured(),
        ], $result['check']->error ? 'Check finished with errors.' : 'Rank check completed.');
    }

    public function discover(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'target' => ['required', 'string', 'max:2048'],
            'country' => ['nullable', 'string', 'size:2'],
            'language' => ['nullable', 'string', 'max:16'],
            'device' => ['nullable', Rule::in(['desktop', 'mobile'])],
            'seeds' => ['nullable', 'array', 'max:8'],
            'seeds.*' => ['string', 'max:255'],
            'verify_ranking' => ['nullable', 'boolean'],
            'verify_limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'max_candidates' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);

        $organizationId = $this->organizationId();
        $actor = $request->user();
        if ($actor) {
            $this->domainAccess->assertCanUseTarget($actor, $organizationId, (string) $validated['target'], 'target');
        }

        try {
            $result = $this->discovery->discover(
                targetUrlOrDomain: $validated['target'],
                country: strtolower((string) ($validated['country'] ?? 'in')),
                language: strtolower((string) ($validated['language'] ?? 'en')),
                device: (string) ($validated['device'] ?? 'desktop'),
                seedPhrases: array_values($validated['seeds'] ?? []),
                verifyRanking: (bool) ($validated['verify_ranking'] ?? true),
                organizationId: $organizationId,
                verifyLimit: (int) ($validated['verify_limit'] ?? 25),
                maxCandidates: (int) ($validated['max_candidates'] ?? 60),
            );
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (Throwable $e) {
            report($e);

            return ApiResponse::error('Keyword discovery failed.', Response::HTTP_BAD_GATEWAY);
        }

        return ApiResponse::success($result, 'Keyword candidates ready.');
    }

    public function import(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phrases' => ['required', 'array', 'min:1', 'max:100'],
            'phrases.*' => ['required', 'string', 'max:255'],
            'target_url' => ['nullable', 'url', 'max:2048'],
            'country' => ['nullable', 'string', 'size:2'],
            'language' => ['nullable', 'string', 'max:16'],
            'device' => ['nullable', Rule::in(['desktop', 'mobile'])],
            'priority' => ['nullable', Rule::in(['high', 'medium', 'low'])],
        ]);

        $organizationId = $this->organizationId();
        $country = strtolower((string) ($validated['country'] ?? 'in'));
        $language = strtolower((string) ($validated['language'] ?? 'en'));
        $device = (string) ($validated['device'] ?? 'desktop');
        $priority = (string) ($validated['priority'] ?? 'medium');
        $targetUrl = $validated['target_url'] ?? null;
        if (is_string($targetUrl) && $targetUrl !== '' && ! str_contains($targetUrl, '://')) {
            $targetUrl = 'https://'.$targetUrl;
        }
        $actor = $request->user();
        if ($actor && is_string($targetUrl) && $targetUrl !== '') {
            $this->domainAccess->assertCanUseTarget($actor, $organizationId, $targetUrl, 'target_url');
        }
        $domain = $this->checks->domainFromUrl($targetUrl);

        $created = [];
        $skipped = [];

        DB::transaction(function () use (
            $validated,
            $organizationId,
            $country,
            $language,
            $device,
            $priority,
            $targetUrl,
            $domain,
            $request,
            &$created,
            &$skipped,
        ): void {
            foreach ($validated['phrases'] as $rawPhrase) {
                $phrase = trim(preg_replace('/\s+/', ' ', (string) $rawPhrase) ?? (string) $rawPhrase);
                if ($phrase === '') {
                    continue;
                }

                $exists = SeoKeyword::query()
                    ->where('organization_id', $organizationId)
                    ->where('phrase', $phrase)
                    ->where('country', $country)
                    ->where('language', $language)
                    ->where('device', $device)
                    ->exists();

                if ($exists) {
                    $skipped[] = $phrase;
                    continue;
                }

                $keyword = SeoKeyword::query()->create([
                    'organization_id' => $organizationId,
                    'phrase' => $phrase,
                    'priority' => $priority,
                    'target_url' => $targetUrl,
                    'target_domain' => $domain,
                    'country' => $country,
                    'language' => $language,
                    'device' => $device,
                    'status' => 'active',
                    'created_by' => $request->user()?->id,
                    'next_check_at' => now(),
                ]);

                $created[] = $this->present($keyword);
            }
        });

        return ApiResponse::success([
            'created' => $created,
            'skipped' => $skipped,
            'created_count' => count($created),
            'skipped_count' => count($skipped),
        ], 'Selected keywords imported.');
    }

    private function assertOrg(SeoKeyword $keyword): void
    {
        if ((string) $keyword->organization_id !== $this->organizationId()) {
            abort(404);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function present(SeoKeyword $keyword): array
    {
        return [
            'id' => $keyword->id,
            'organization_id' => $keyword->organization_id,
            'phrase' => $keyword->phrase,
            'priority' => $keyword->priority,
            'target_url' => $keyword->target_url,
            'target_domain' => $keyword->target_domain,
            'country' => $keyword->country,
            'language' => $keyword->language,
            'device' => $keyword->device,
            'tags' => $keyword->tags ?? [],
            'notes' => $keyword->notes,
            'status' => $keyword->status,
            'current_google_position' => $keyword->current_google_position,
            'current_google_url' => $keyword->current_google_url,
            'previous_google_position' => $keyword->previous_google_position,
            'position_change' => $keyword->positionChange(),
            'current_ai_cited' => $keyword->current_ai_cited,
            'last_checked_at' => optional($keyword->last_checked_at)?->toIso8601String(),
            'next_check_at' => optional($keyword->next_check_at)?->toIso8601String(),
            'created_at' => optional($keyword->created_at)?->toIso8601String(),
            'updated_at' => optional($keyword->updated_at)?->toIso8601String(),
        ];
    }
}
