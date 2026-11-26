<?php

namespace App\Services\MarketingSeo;

use App\Services\Integrations\IntegrationSettingsService;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class KeywordDiscoveryService
{
    public function __construct(
        private readonly KeywordRankCheckService $rankChecks,
        private readonly IntegrationSettingsService $integrations,
    ) {}

    public function isConfigured(): bool
    {
        return $this->rankChecks->providerName() === 'serpapi' && $this->rankChecks->isProviderConfigured();
    }

    /**
     * Discover candidate keywords for a domain via SerpAPI (related searches + autocomplete),
     * then optionally verify which ones currently show the domain in Google organic results.
     *
     * @param  list<string>  $seedPhrases
     * @return array{
     *   domain:string,
     *   country:string,
     *   language:string,
     *   device:string,
     *   candidates:list<array{
     *     phrase:string,
     *     source:string,
     *     ranking:bool,
     *     google_position:?int,
     *     google_url:?string,
     *     already_tracked:bool
     *   }>,
     *   note:string
     * }
     */
    public function discover(
        string $targetUrlOrDomain,
        string $country = 'in',
        string $language = 'en',
        string $device = 'desktop',
        array $seedPhrases = [],
        bool $verifyRanking = true,
        ?string $organizationId = null,
        int $verifyLimit = 25,
        int $maxCandidates = 60,
    ): array {
        if (! $this->isConfigured()) {
            throw new RuntimeException(
                'Keyword discovery requires SerpAPI. Set it in Settings → API integrations (or SEO_KEYWORDS_PROVIDER=serpapi + SERPAPI_KEY).'
            );
        }

        $domain = $this->rankChecks->domainFromUrl(
            str_contains($targetUrlOrDomain, '://') ? $targetUrlOrDomain : 'https://'.$targetUrlOrDomain
        );
        if ($domain === null || $domain === '') {
            throw new RuntimeException('A valid domain or URL is required.');
        }

        $brand = preg_replace('/\.[a-z0-9.-]+$/i', '', $domain) ?: $domain;
        $brand = str_replace(['-', '_'], ' ', (string) $brand);

        $seeds = [];
        foreach (array_merge([$brand, $domain], $seedPhrases) as $seed) {
            $normalized = $this->normalizePhrase((string) $seed);
            if ($normalized !== '') {
                $seeds[$normalized] = true;
            }
        }
        $seedList = array_keys($seeds);

        /** @var array<string, array{phrase:string,source:string}> $candidates */
        $candidates = [];

        foreach (array_slice($seedList, 0, 8) as $seed) {
            foreach ($this->relatedFromGoogleSearch($seed, $country, $language, $device) as $row) {
                $phrase = $this->normalizePhrase($row['phrase']);
                if ($phrase === '' || isset($candidates[$phrase])) {
                    continue;
                }
                $candidates[$phrase] = ['phrase' => $phrase, 'source' => $row['source']];
            }

            foreach ($this->autocompleteSuggestions($seed, $country, $language) as $phraseRaw) {
                $phrase = $this->normalizePhrase($phraseRaw);
                if ($phrase === '' || isset($candidates[$phrase])) {
                    continue;
                }
                $candidates[$phrase] = ['phrase' => $phrase, 'source' => 'autocomplete'];
            }
        }

        // Always include brand/domain-ish seeds as candidates.
        foreach ($seedList as $seed) {
            if (! isset($candidates[$seed])) {
                $candidates[$seed] = ['phrase' => $seed, 'source' => 'seed'];
            }
        }

        $tracked = [];
        if ($organizationId) {
            $tracked = \App\Models\SeoKeyword::query()
                ->where('organization_id', $organizationId)
                ->where('country', strtolower($country))
                ->where('language', strtolower($language))
                ->where('device', $device === 'mobile' ? 'mobile' : 'desktop')
                ->pluck('phrase')
                ->map(fn ($p) => $this->normalizePhrase((string) $p))
                ->filter()
                ->flip()
                ->all();
        }

        $targetUrl = str_contains($targetUrlOrDomain, '://')
            ? $targetUrlOrDomain
            : 'https://'.$domain;

        $rows = [];
        $verifyBudget = $verifyRanking ? max(1, min(50, $verifyLimit)) : 0;
        $maxCandidates = max(10, min(100, $maxCandidates));
        $verified = 0;

        foreach ($candidates as $candidate) {
            $ranking = false;
            $position = null;
            $url = null;
            $wasVerified = false;

            if ($verified < $verifyBudget) {
                $wasVerified = true;
                try {
                    $check = $this->probeRank($candidate['phrase'], $domain, $country, $language, $device);
                    $position = $check['google_position'];
                    $url = $check['google_url'];
                    $ranking = $position !== null;
                } catch (\Throwable) {
                    // Keep candidate even if one probe fails.
                }
                $verified++;
            }

            $rows[] = [
                'phrase' => $candidate['phrase'],
                'source' => $candidate['source'],
                'ranking' => $ranking,
                'google_position' => $position,
                'google_url' => $url,
                'already_tracked' => isset($tracked[$candidate['phrase']]),
                'target_url' => $targetUrl,
                'verified' => $wasVerified,
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            if ($a['ranking'] !== $b['ranking']) {
                return $a['ranking'] ? -1 : 1;
            }
            $pa = $a['google_position'] ?? 9999;
            $pb = $b['google_position'] ?? 9999;
            if ($pa !== $pb) {
                return $pa <=> $pb;
            }

            return strcmp($a['phrase'], $b['phrase']);
        });

        return [
            'domain' => $domain,
            'country' => strtolower($country),
            'language' => strtolower($language),
            'device' => $device === 'mobile' ? 'mobile' : 'desktop',
            'target_url' => $targetUrl,
            'verify_limit' => $verifyBudget,
            'candidates' => array_values(array_slice($rows, 0, $maxCandidates)),
            'note' => 'Candidates come from Google related searches and autocomplete via SerpAPI. '
                .'Up to '.$verifyBudget.' phrases were probed for current organic ranking of '.$domain.'. '
                .'More candidates may appear without a rank until probed. '
                .'For a complete Search Console query list, a GSC integration can be added later.',
        ];
    }

    /**
     * @return list<array{phrase:string,source:string}>
     */
    private function relatedFromGoogleSearch(string $query, string $country, string $language, string $device): array
    {
        $payload = $this->serpGet([
            'engine' => 'google',
            'q' => $query,
            'gl' => strtolower($country),
            'hl' => strtolower($language),
            'device' => $device === 'mobile' ? 'mobile' : 'desktop',
            'num' => 10,
        ]);

        $out = [];
        foreach (['related_searches', 'related_questions', 'people_also_ask'] as $bucket) {
            $items = $payload[$bucket] ?? [];
            if (! is_array($items)) {
                continue;
            }
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $phrase = (string) ($item['query'] ?? $item['question'] ?? $item['title'] ?? '');
                if ($phrase !== '') {
                    $out[] = ['phrase' => $phrase, 'source' => $bucket];
                }
            }
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function autocompleteSuggestions(string $query, string $country, string $language): array
    {
        try {
            $payload = $this->serpGet([
                'engine' => 'google_autocomplete',
                'q' => $query,
                'gl' => strtolower($country),
                'hl' => strtolower($language),
            ]);
        } catch (\Throwable) {
            return [];
        }

        $suggestions = $payload['suggestions'] ?? [];
        if (! is_array($suggestions)) {
            return [];
        }

        $out = [];
        foreach ($suggestions as $row) {
            if (is_array($row)) {
                $value = (string) ($row['value'] ?? $row['suggestion'] ?? '');
            } else {
                $value = (string) $row;
            }
            if ($value !== '') {
                $out[] = $value;
            }
        }

        return $out;
    }

    /**
     * @return array{google_position:?int, google_url:?string}
     */
    private function probeRank(
        string $phrase,
        string $domain,
        string $country,
        string $language,
        string $device,
    ): array {
        $payload = $this->serpGet([
            'engine' => 'google',
            'q' => $phrase,
            'gl' => strtolower($country),
            'hl' => strtolower($language),
            'device' => $device === 'mobile' ? 'mobile' : 'desktop',
            'num' => min(100, (int) config('seo-keywords.max_organic_results', 100)),
        ]);

        $organic = is_array($payload['organic_results'] ?? null) ? $payload['organic_results'] : [];
        foreach ($organic as $row) {
            if (! is_array($row)) {
                continue;
            }
            $link = (string) ($row['link'] ?? '');
            $host = $this->rankChecks->domainFromUrl($link);
            if ($host === null) {
                continue;
            }
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                $position = isset($row['position']) ? (int) $row['position'] : null;

                return [
                    'google_position' => $position,
                    'google_url' => $link !== '' ? $link : null,
                ];
            }
        }

        return ['google_position' => null, 'google_url' => null];
    }

    /**
     * @param  array<string, scalar>  $query
     * @return array<string, mixed>
     */
    private function serpGet(array $query): array
    {
        $key = $this->integrations->serpapiKey();
        if ($key === '') {
            throw new RuntimeException('SerpAPI key is missing.');
        }
        $endpoint = (string) config('seo-keywords.serpapi.endpoint');
        $timeout = (int) config('seo-keywords.http_timeout_seconds', 20);

        $response = Http::timeout($timeout)->get($endpoint, [
            ...$query,
            'api_key' => $key,
        ]);

        if (! $response->successful()) {
            throw new RuntimeException('SerpAPI request failed (HTTP '.$response->status().').');
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            throw new RuntimeException('SerpAPI returned an invalid response.');
        }

        return $payload;
    }

    private function normalizePhrase(string $phrase): string
    {
        $phrase = trim(preg_replace('/\s+/', ' ', $phrase) ?? $phrase);

        return mb_strtolower($phrase);
    }
}
