<?php

namespace App\Services\Ai;

use App\Models\DnsDomain;
use App\Models\ExperienceMonitoringTest;
use App\Models\Invoice;
use App\Models\MonitoringCheck;
use App\Models\Organization;
use App\Models\SeoKeyword;
use App\Models\Vendor;
use App\Services\Integrations\IntegrationSettingsService;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class OrganizationChatService
{
    public function __construct(private readonly IntegrationSettingsService $integrations) {}

    public function isConfigured(): bool
    {
        return $this->integrations->xaiApiKey() !== '';
    }

    /**
     * @param  list<array{role:string,content:string}>  $history
     * @return array{reply:string,model:string,organization:array{id:string,name:string}|null,context_hits:list<array<string,mixed>>}
     */
    public function chat(?Organization $organization, string $message, array $history = []): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException(
                'AI chat is not configured. Add an xAI API key in Settings → API.'
            );
        }

        $message = trim($message);
        if ($message === '') {
            throw new RuntimeException('Message is required.');
        }

        $contextHits = $organization
            ? $this->searchOrganizationContext($organization, $message)
            : [];
        $contextBlock = $organization
            ? $this->formatContext($organization, $contextHits)
            : 'No organization is selected. Answer general VendorPulse / product questions. If the user asks for org-specific data, tell them to pick an organization first.';

        $system = <<<'PROMPT'
You are VendorPulse Assistant, a global in-app chatbot.
Users can ask anything: organization data questions, product how-tos, SEO, security, DNS, monitoring, vendors/invoices, or general guidance.
When the question relates to the active organization, use the provided organization context and do not invent records.
When the question is general, answer helpfully without requiring organization records.
Be concise, practical, and clear. Prefer short paragraphs or bullets.
Never provide offensive exploit steps or credentials.
PROMPT;

        $messages = [
            ['role' => 'system', 'content' => $system],
            ['role' => 'system', 'content' => $contextBlock],
        ];

        foreach (array_slice($history, -8) as $turn) {
            $role = ($turn['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
            $content = trim((string) ($turn['content'] ?? ''));
            if ($content === '') {
                continue;
            }
            $messages[] = ['role' => $role, 'content' => $content];
        }

        $messages[] = ['role' => 'user', 'content' => $message];

        $base = $this->integrations->xaiBaseUrl();
        $model = $this->integrations->xaiModel();
        $timeout = (int) config('xai.timeout_seconds', 45);

        $response = Http::timeout($timeout)
            ->withToken($this->integrations->xaiApiKey())
            ->acceptJson()
            ->post($base.'/chat/completions', [
                'model' => $model,
                'temperature' => 0.45,
                'max_tokens' => (int) config('xai.max_tokens', 900),
                'messages' => $messages,
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('xAI request failed (HTTP '.$response->status().').');
        }

        $text = data_get($response->json(), 'choices.0.message.content');
        if (! is_string($text) || trim($text) === '') {
            throw new RuntimeException('xAI returned an empty reply.');
        }

        return [
            'reply' => trim($text),
            'model' => $model,
            'organization' => $organization ? [
                'id' => (string) $organization->id,
                'name' => (string) $organization->name,
            ] : null,
            'context_hits' => $contextHits,
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function searchOrganizationContext(Organization $organization, string $message): array
    {
        $orgId = $organization->id;
        $terms = $this->searchTerms($message);
        $hits = [
            [
                'type' => 'organization',
                'id' => $organization->id,
                'title' => $organization->name,
                'summary' => 'Active organization context for this chat.',
            ],
        ];

        $vendorQuery = Vendor::query()
            ->withoutGlobalScopes()
            ->where('company_id', $orgId)
            ->orderByDesc('updated_at')
            ->limit(8);
        if ($terms !== []) {
            $vendorQuery->where(function ($q) use ($terms): void {
                foreach ($terms as $term) {
                    $like = '%'.$term.'%';
                    $q->orWhere('name', 'ilike', $like)
                        ->orWhere('website', 'ilike', $like)
                        ->orWhere('billing_email', 'ilike', $like)
                        ->orWhere('support_email', 'ilike', $like);
                }
            });
        }
        foreach ($vendorQuery->get(['id', 'name', 'website', 'billing_email', 'status']) as $vendor) {
            $status = $vendor->status instanceof \BackedEnum ? $vendor->status->value : (string) ($vendor->status ?? 'n/a');
            $hits[] = [
                'type' => 'vendor',
                'id' => $vendor->id,
                'title' => $vendor->name,
                'summary' => trim(($vendor->website ?: 'no website').' · '.($vendor->billing_email ?: 'no email').' · status '.$status),
            ];
        }

        $monitorQuery = MonitoringCheck::query()
            ->withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->orderByDesc('updated_at')
            ->limit(8);
        if ($terms !== []) {
            $monitorQuery->where(function ($q) use ($terms): void {
                foreach ($terms as $term) {
                    $like = '%'.$term.'%';
                    $q->orWhere('name', 'ilike', $like)->orWhere('endpoint', 'ilike', $like);
                }
            });
        }
        foreach ($monitorQuery->get(['id', 'name', 'endpoint', 'last_status', 'enabled']) as $check) {
            $hits[] = [
                'type' => 'monitoring',
                'id' => $check->id,
                'title' => $check->name,
                'summary' => trim(($check->endpoint ?: '').' · status '.($check->last_status ?? 'n/a').' · enabled '.($check->enabled ? 'yes' : 'no')),
            ];
        }

        $keywordQuery = SeoKeyword::query()
            ->withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->orderByDesc('updated_at')
            ->limit(10);
        if ($terms !== []) {
            $keywordQuery->where(function ($q) use ($terms): void {
                foreach ($terms as $term) {
                    $like = '%'.$term.'%';
                    $q->orWhere('phrase', 'ilike', $like)
                        ->orWhere('target_domain', 'ilike', $like)
                        ->orWhere('target_url', 'ilike', $like);
                }
            });
        }
        foreach ($keywordQuery->get(['id', 'phrase', 'current_google_position', 'target_domain', 'country', 'status']) as $keyword) {
            $pos = $keyword->current_google_position !== null ? '#'.$keyword->current_google_position : 'unranked';
            $hits[] = [
                'type' => 'keyword',
                'id' => $keyword->id,
                'title' => $keyword->phrase,
                'summary' => $pos.' · '.($keyword->target_domain ?: 'no domain').' · '.$keyword->country.' · '.$keyword->status,
            ];
        }

        $invoiceQuery = Invoice::query()
            ->withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->orderByDesc('updated_at')
            ->limit(6);
        if ($terms !== []) {
            $invoiceQuery->where(function ($q) use ($terms): void {
                foreach ($terms as $term) {
                    $like = '%'.$term.'%';
                    $q->orWhere('number', 'ilike', $like)
                        ->orWhere('status', 'ilike', $like)
                        ->orWhere('description', 'ilike', $like);
                }
            });
        }
        foreach ($invoiceQuery->get(['id', 'number', 'status', 'amount_cents', 'currency']) as $invoice) {
            $amount = number_format(((int) ($invoice->amount_cents ?? 0)) / 100, 2);
            $hits[] = [
                'type' => 'invoice',
                'id' => $invoice->id,
                'title' => $invoice->number ?: 'Invoice',
                'summary' => ($invoice->status ?? 'n/a').' · '.($invoice->currency ?? '').' '.$amount,
            ];
        }

        $expQuery = ExperienceMonitoringTest::query()
            ->withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->orderByDesc('updated_at')
            ->limit(6);
        if ($terms !== []) {
            $expQuery->where(function ($q) use ($terms): void {
                foreach ($terms as $term) {
                    $like = '%'.$term.'%';
                    $q->orWhere('name', 'ilike', $like)
                        ->orWhere('login_url', 'ilike', $like)
                        ->orWhere('dashboard_url', 'ilike', $like);
                }
            });
        }
        foreach ($expQuery->get(['id', 'name', 'login_url', 'dashboard_url', 'enabled', 'last_status']) as $test) {
            $hits[] = [
                'type' => 'experience_monitoring',
                'id' => $test->id,
                'title' => $test->name,
                'summary' => trim(($test->dashboard_url ?: $test->login_url ?: '').' · status '.($test->last_status ?? 'n/a').' · enabled '.($test->enabled ? 'yes' : 'no')),
            ];
        }

        $dnsQuery = DnsDomain::query()
            ->withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->orderByDesc('updated_at')
            ->limit(6);
        if ($terms !== []) {
            $dnsQuery->where(function ($q) use ($terms): void {
                foreach ($terms as $term) {
                    $q->orWhere('name', 'ilike', '%'.$term.'%');
                }
            });
        }
        foreach ($dnsQuery->get(['id', 'name', 'provider']) as $domain) {
            $hits[] = [
                'type' => 'dns_domain',
                'id' => $domain->id,
                'title' => $domain->name,
                'summary' => (string) ($domain->provider ?: 'manual'),
            ];
        }

        return array_slice($hits, 0, 30);
    }

    /**
     * @param  list<array<string,mixed>>  $hits
     */
    private function formatContext(Organization $organization, array $hits): string
    {
        $lines = [
            'Active organization: '.$organization->name.' (id '.$organization->id.')',
            'Organization records for grounding (may be sparse):',
        ];

        foreach ($hits as $hit) {
            $lines[] = sprintf(
                '- [%s] %s — %s',
                (string) ($hit['type'] ?? 'item'),
                (string) ($hit['title'] ?? 'Untitled'),
                (string) ($hit['summary'] ?? '')
            );
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    private function searchTerms(string $message): array
    {
        $normalized = mb_strtolower($message);
        $normalized = preg_replace('/[^a-z0-9.\-\s]/i', ' ', $normalized) ?? $normalized;
        $parts = preg_split('/\s+/', trim($normalized)) ?: [];

        $stop = [
            'a', 'an', 'the', 'and', 'or', 'of', 'to', 'for', 'in', 'on', 'is', 'are', 'was', 'were',
            'what', 'which', 'who', 'how', 'when', 'where', 'why', 'me', 'my', 'our', 'this', 'that',
            'with', 'from', 'about', 'please', 'show', 'list', 'find', 'get', 'tell', 'can', 'you',
            'anything', 'something', 'help',
        ];

        $terms = [];
        foreach ($parts as $part) {
            if (strlen($part) < 2 || in_array($part, $stop, true)) {
                continue;
            }
            $terms[$part] = true;
        }

        return array_slice(array_keys($terms), 0, 8);
    }
}
