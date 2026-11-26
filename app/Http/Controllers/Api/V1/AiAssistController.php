<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Ai\XaiAssistService;
use App\Services\Integrations\IntegrationSettingsService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class AiAssistController extends BaseApiController
{
    public function __construct(
        private readonly XaiAssistService $xai,
        private readonly IntegrationSettingsService $integrations,
    ) {}

    public function status(): JsonResponse
    {
        return ApiResponse::success([
            'configured' => $this->xai->isConfigured(),
            'provider' => 'xai',
            'model' => $this->integrations->xaiModel(),
        ]);
    }

    public function finding(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'source' => ['nullable', 'string', Rule::in(['security-audit', 'on-page-seo', 'dns-check', 'vapt'])],
            'target' => ['nullable', 'string', 'max:2048'],
            'title' => ['required', 'string', 'max:255'],
            'status' => ['nullable', 'string', 'max:32'],
            'severity' => ['nullable', 'string', 'max:16'],
            'category' => ['nullable', 'string', 'max:64'],
            'explanation' => ['nullable', 'string', 'max:5000'],
            'suggestion' => ['nullable', 'string', 'max:5000'],
            'evidence' => ['nullable', 'array'],
        ]);

        try {
            $result = $this->xai->suggestFix($validated);
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (Throwable $e) {
            report($e);

            return ApiResponse::error('AI Assist failed. Try again shortly.', Response::HTTP_BAD_GATEWAY);
        }

        return ApiResponse::success($result, 'AI suggestion ready.');
    }
}
