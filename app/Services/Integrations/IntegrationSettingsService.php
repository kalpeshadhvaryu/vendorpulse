<?php

namespace App\Services\Integrations;

use App\Models\SystemSetting;
use Illuminate\Database\QueryException;
use Illuminate\Encryption\MissingAppKeyException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Throwable;

class IntegrationSettingsService
{
    public const SETTINGS_KEY = 'integration_api_settings';

    /**
     * @return array{
     *   seo_provider:string,
     *   serpapi_key:?string,
     *   google_cse_key:?string,
     *   google_cse_cx:?string,
     *   xai_api_key:?string,
     *   xai_model:?string,
     *   xai_base_url:?string
     * }
     */
    public function raw(): array
    {
        if (! $this->hasSystemSettingsTable()) {
            return [];
        }

        try {
            $value = SystemSetting::query()->where('key', self::SETTINGS_KEY)->value('value');
        } catch (QueryException) {
            return [];
        }

        return is_array($value) ? $value : [];
    }

    /**
     * Public/safe payload for Settings UI (never returns secret values).
     *
     * @return array<string, mixed>
     */
    public function present(): array
    {
        $raw = $this->raw();

        return [
            'seo_provider' => $this->seoProvider(),
            'has_serpapi_key' => $this->serpapiKey() !== '',
            'serpapi_key_source' => $this->secretSource('serpapi_key', (string) config('seo-keywords.serpapi.key')),
            'has_google_cse_key' => $this->googleCseKey() !== '',
            'has_google_cse_cx' => $this->googleCseCx() !== '',
            'google_cse_cx' => $this->googleCseCx() !== '' ? $this->googleCseCx() : null,
            'has_xai_api_key' => $this->xaiApiKey() !== '',
            'xai_api_key_source' => $this->secretSource('xai_api_key', (string) config('xai.api_key')),
            'xai_model' => $this->xaiModel(),
            'xai_base_url' => $this->xaiBaseUrl(),
            'env_fallback_enabled' => true,
        ];
    }

    public function seoProvider(): string
    {
        $raw = $this->raw();
        $fromDb = strtolower(trim((string) ($raw['seo_provider'] ?? '')));
        if (in_array($fromDb, ['serpapi', 'google_cse', 'none'], true)) {
            return $fromDb;
        }

        return strtolower((string) config('seo-keywords.provider', 'none'));
    }

    public function serpapiKey(): string
    {
        return $this->resolvedSecret('serpapi_key', (string) config('seo-keywords.serpapi.key'));
    }

    public function googleCseKey(): string
    {
        return $this->resolvedSecret('google_cse_key', (string) config('seo-keywords.google_cse.key'));
    }

    public function googleCseCx(): string
    {
        $raw = $this->raw();
        $fromDb = trim((string) ($raw['google_cse_cx'] ?? ''));
        if ($fromDb !== '') {
            return $fromDb;
        }

        return trim((string) config('seo-keywords.google_cse.cx'));
    }

    public function xaiApiKey(): string
    {
        return $this->resolvedSecret('xai_api_key', (string) config('xai.api_key'));
    }

    public function xaiModel(): string
    {
        $raw = $this->raw();
        $fromDb = trim((string) ($raw['xai_model'] ?? ''));
        if ($fromDb !== '') {
            return $fromDb;
        }

        return (string) config('xai.model', 'grok-3-mini');
    }

    public function xaiBaseUrl(): string
    {
        $raw = $this->raw();
        $fromDb = rtrim(trim((string) ($raw['xai_base_url'] ?? '')), '/');
        if ($fromDb !== '') {
            return $fromDb;
        }

        return rtrim((string) config('xai.base_url', 'https://api.x.ai/v1'), '/');
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(array $input): array
    {
        $existing = $this->raw();

        $seoProvider = strtolower(trim((string) ($input['seo_provider'] ?? ($existing['seo_provider'] ?? 'none'))));
        if (! in_array($seoProvider, ['serpapi', 'google_cse', 'none'], true)) {
            $seoProvider = 'none';
        }

        $settings = [
            'seo_provider' => $seoProvider,
            'serpapi_key' => $existing['serpapi_key'] ?? null,
            'google_cse_key' => $existing['google_cse_key'] ?? null,
            'google_cse_cx' => $existing['google_cse_cx'] ?? null,
            'xai_api_key' => $existing['xai_api_key'] ?? null,
            'xai_model' => $existing['xai_model'] ?? null,
            'xai_base_url' => $existing['xai_base_url'] ?? null,
        ];

        foreach (['serpapi_key', 'google_cse_key', 'xai_api_key'] as $secretField) {
            if (! array_key_exists($secretField, $input)) {
                continue;
            }
            $incoming = trim((string) ($input[$secretField] ?? ''));
            if ($incoming === '') {
                // Empty string means "leave unchanged". Use clear_* flags to remove.
                continue;
            }
            $settings[$secretField] = $this->encryptSecret($incoming);
        }

        foreach (['clear_serpapi_key', 'clear_google_cse_key', 'clear_xai_api_key'] as $clearFlag) {
            if (! empty($input[$clearFlag])) {
                $field = match ($clearFlag) {
                    'clear_serpapi_key' => 'serpapi_key',
                    'clear_google_cse_key' => 'google_cse_key',
                    default => 'xai_api_key',
                };
                $settings[$field] = null;
            }
        }

        if (array_key_exists('google_cse_cx', $input)) {
            $cx = trim((string) ($input['google_cse_cx'] ?? ''));
            $settings['google_cse_cx'] = $cx !== '' ? $cx : null;
        }

        if (array_key_exists('xai_model', $input)) {
            $model = trim((string) ($input['xai_model'] ?? ''));
            $settings['xai_model'] = $model !== '' ? $model : null;
        }

        if (array_key_exists('xai_base_url', $input)) {
            $base = rtrim(trim((string) ($input['xai_base_url'] ?? '')), '/');
            $settings['xai_base_url'] = $base !== '' ? $base : null;
        }

        SystemSetting::query()->updateOrCreate(
            ['key' => self::SETTINGS_KEY],
            ['value' => $settings]
        );

        return $this->present();
    }

    private function resolvedSecret(string $dbField, string $envFallback): string
    {
        $raw = $this->raw();
        $encrypted = $raw[$dbField] ?? null;
        if (is_string($encrypted) && $encrypted !== '') {
            try {
                $plain = Crypt::decryptString($encrypted);

                return trim($plain);
            } catch (Throwable) {
                // Fall through to env.
            }
        }

        return trim($envFallback);
    }

    private function secretSource(string $dbField, string $envFallback): string
    {
        $raw = $this->raw();
        $encrypted = $raw[$dbField] ?? null;
        if (is_string($encrypted) && $encrypted !== '') {
            try {
                $plain = Crypt::decryptString($encrypted);
                if (trim($plain) !== '') {
                    return 'settings';
                }
            } catch (Throwable) {
                // ignore
            }
        }

        return trim($envFallback) !== '' ? 'env' : 'none';
    }

    private function encryptSecret(string $plain): string
    {
        try {
            return Crypt::encryptString($plain);
        } catch (MissingAppKeyException $e) {
            throw $e;
        }
    }

    private function hasSystemSettingsTable(): bool
    {
        try {
            return Schema::hasTable('system_settings');
        } catch (QueryException) {
            return false;
        }
    }
}
