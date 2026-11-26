<?php

namespace App\Services\Ai;

use App\Services\Integrations\IntegrationSettingsService;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class XaiAssistService
{
    public function __construct(private readonly IntegrationSettingsService $integrations) {}

    public function isConfigured(): bool
    {
        return $this->integrations->xaiApiKey() !== '';
    }

    /**
     * @param  array{
     *   source?:string,
     *   target?:string|null,
     *   title:string,
     *   status?:string|null,
     *   severity?:string|null,
     *   category?:string|null,
     *   explanation?:string|null,
     *   suggestion?:string|null,
     *   evidence?:array<string,mixed>|null
     * }  $finding
     * @return array{suggestion:string,model:string,cached:bool}
     */
    public function suggestFix(array $finding): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException(
                'xAI is not configured. Add the API key in Settings → API integrations (or set XAI_API_KEY).'
            );
        }

        $title = trim((string) ($finding['title'] ?? ''));
        if ($title === '') {
            throw new RuntimeException('Finding title is required.');
        }

        $system = <<<'PROMPT'
You are VendorPulse AI Assist for authorized website security and web-health remediation.
Give practical, defensive fix guidance only. Do not provide exploit payloads, brute-force advice, or offensive attack steps.
Structure the answer as:
1) What this means (2-3 sentences)
2) Why it matters
3) How to fix (numbered steps, concrete)
4) How to verify
Keep it concise and actionable for an engineer or site owner.
PROMPT;

        $user = json_encode([
            'product' => 'VendorPulse',
            'source' => $finding['source'] ?? 'security-audit',
            'target' => $finding['target'] ?? null,
            'finding' => [
                'title' => $title,
                'status' => $finding['status'] ?? null,
                'severity' => $finding['severity'] ?? null,
                'category' => $finding['category'] ?? null,
                'explanation' => $finding['explanation'] ?? null,
                'built_in_suggestion' => $finding['suggestion'] ?? null,
                'evidence' => $finding['evidence'] ?? null,
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $base = $this->integrations->xaiBaseUrl();
        $model = $this->integrations->xaiModel();
        $timeout = (int) config('xai.timeout_seconds', 45);

        $response = Http::timeout($timeout)
            ->withToken($this->integrations->xaiApiKey())
            ->acceptJson()
            ->post($base.'/chat/completions', [
                'model' => $model,
                'temperature' => 0.3,
                'max_tokens' => (int) config('xai.max_tokens', 900),
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => (string) $user],
                ],
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('xAI request failed (HTTP '.$response->status().').');
        }

        $payload = $response->json();
        $text = data_get($payload, 'choices.0.message.content');
        if (! is_string($text) || trim($text) === '') {
            throw new RuntimeException('xAI returned an empty suggestion.');
        }

        return [
            'suggestion' => trim($text),
            'model' => $model,
            'cached' => false,
        ];
    }
}
