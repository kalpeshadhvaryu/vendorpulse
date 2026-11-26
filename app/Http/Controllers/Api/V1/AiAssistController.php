<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\AiChatMessage;
use App\Models\AiChatThread;
use App\Models\Organization;
use App\Services\Ai\OrganizationChatService;
use App\Services\Ai\XaiAssistService;
use App\Services\Integrations\IntegrationSettingsService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class AiAssistController extends BaseApiController
{
    public function __construct(
        private readonly XaiAssistService $xai,
        private readonly OrganizationChatService $orgChat,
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

    public function threads(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'trashed' => ['sometimes', 'boolean'],
        ]);

        $user = $request->user();
        $organizationId = $this->organizationIdOrNull();
        $trashed = (bool) ($validated['trashed'] ?? false);

        $query = AiChatThread::query()
            ->where('user_id', $user->id)
            ->when($trashed, fn ($q) => $q->onlyTrashed())
            ->when(! $trashed, function ($q): void {
                $q->orderByRaw('pinned_at IS NULL ASC')
                    ->orderByDesc('pinned_at');
            })
            ->when($trashed, fn ($q) => $q->orderByDesc('deleted_at'))
            ->orderByDesc('last_message_at')
            ->orderByDesc('updated_at');

        // Include threads for the active org plus general (null org) chats.
        if ($organizationId) {
            $query->where(function ($q) use ($organizationId): void {
                $q->whereNull('organization_id')
                    ->orWhere('organization_id', $organizationId);
            });
        }

        $limit = $trashed ? AiChatThread::TRASH_LIST_LIMIT : AiChatThread::LIST_LIMIT;
        $threads = $query->limit($limit)->get()->map(fn (AiChatThread $thread) => $this->serializeThread($thread));

        return ApiResponse::success([
            'threads' => $threads,
            'meta' => [
                'trashed' => $trashed,
                'list_limit' => $limit,
                'trash_retention_days' => AiChatThread::TRASH_RETENTION_DAYS,
            ],
        ]);
    }

    public function showThread(Request $request, string $thread): JsonResponse
    {
        $model = $this->findOwnedThread($request, $thread);
        $model->load('messages');

        return ApiResponse::success([
            'thread' => $this->serializeThread($model, withMessages: true),
        ]);
    }

    public function storeThread(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
        ]);

        $thread = AiChatThread::query()->create([
            'user_id' => $request->user()->id,
            'organization_id' => $this->organizationIdOrNull(),
            'title' => trim((string) ($validated['title'] ?? '')) ?: 'New chat',
            'last_message_at' => now(),
        ]);

        return ApiResponse::success([
            'thread' => $this->serializeThread($thread, withMessages: true),
        ], 'Chat created.', Response::HTTP_CREATED);
    }

    public function updateThread(Request $request, string $thread): JsonResponse
    {
        $model = $this->findOwnedThread($request, $thread);

        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'max:255'],
            'pinned' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('title', $validated)) {
            $title = trim((string) $validated['title']);
            $model->title = $title !== '' ? $title : 'New chat';
        }

        if (array_key_exists('pinned', $validated)) {
            $model->pinned_at = $validated['pinned'] ? now() : null;
        }

        $model->save();

        return ApiResponse::success([
            'thread' => $this->serializeThread($model),
        ], 'Chat updated.');
    }

    public function destroyThread(Request $request, string $thread): JsonResponse
    {
        $model = $this->findOwnedThread($request, $thread);
        $model->delete();

        return ApiResponse::success([
            'trash_retention_days' => AiChatThread::TRASH_RETENTION_DAYS,
            'permanently_deletes_at' => optional($model->fresh()?->permanentlyDeletesAt())?->toIso8601String(),
        ], 'Chat moved to trash. It will be permanently deleted after '.AiChatThread::TRASH_RETENTION_DAYS.' days.');
    }

    public function restoreThread(Request $request, string $thread): JsonResponse
    {
        $model = $this->findOwnedThread($request, $thread, withTrashed: true);
        if (! $model->trashed()) {
            return ApiResponse::error('Chat is not in trash.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $model->restore();

        return ApiResponse::success([
            'thread' => $this->serializeThread($model->fresh()),
        ], 'Chat restored.');
    }

    public function forceDestroyThread(Request $request, string $thread): JsonResponse
    {
        $model = $this->findOwnedThread($request, $thread, withTrashed: true);
        $model->forceDelete();

        return ApiResponse::success(null, 'Chat permanently deleted.');
    }

    public function chat(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:4000'],
            'thread_id' => ['nullable', 'uuid'],
            'history' => ['nullable', 'array', 'max:12'],
            'history.*.role' => ['required', 'string', Rule::in(['user', 'assistant'])],
            'history.*.content' => ['required', 'string', 'max:4000'],
        ]);

        $organizationId = $this->organizationIdOrNull();
        $organization = $organizationId
            ? Organization::query()->find($organizationId)
            : null;

        $thread = null;
        if (! empty($validated['thread_id'])) {
            $thread = $this->findOwnedThread($request, (string) $validated['thread_id']);
        } else {
            $thread = AiChatThread::query()->create([
                'user_id' => $request->user()->id,
                'organization_id' => $organizationId,
                'title' => $this->titleFromMessage((string) $validated['message']),
                'last_message_at' => now(),
            ]);
        }

        $history = array_values($validated['history'] ?? []);
        if ($history === [] && $thread->exists) {
            $history = $thread->messages()
                ->orderBy('created_at')
                ->orderBy('id')
                ->limit(12)
                ->get(['role', 'content'])
                ->map(fn (AiChatMessage $m) => [
                    'role' => $m->role,
                    'content' => $m->content,
                ])
                ->all();
        }

        try {
            $result = $this->orgChat->chat(
                $organization,
                (string) $validated['message'],
                $history,
            );
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (Throwable $e) {
            report($e);

            $hint = config('app.debug') ? ' '.$e->getMessage() : '';

            return ApiResponse::error(
                'Chat failed. Try again shortly.'.$hint,
                Response::HTTP_BAD_GATEWAY
            );
        }

        $now = now();
        AiChatMessage::query()->create([
            'ai_chat_thread_id' => $thread->id,
            'role' => 'user',
            'content' => (string) $validated['message'],
        ]);
        AiChatMessage::query()->create([
            'ai_chat_thread_id' => $thread->id,
            'role' => 'assistant',
            'content' => (string) $result['reply'],
        ]);

        if ($thread->title === 'New chat') {
            $thread->title = $this->titleFromMessage((string) $validated['message']);
        }
        $thread->last_message_at = $now;
        $thread->save();

        $result['thread_id'] = $thread->id;
        $result['thread'] = $this->serializeThread($thread->fresh());

        return ApiResponse::success($result, 'Chat reply ready.');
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

    private function findOwnedThread(Request $request, string $threadId, bool $withTrashed = false): AiChatThread
    {
        $query = AiChatThread::query()
            ->where('id', $threadId)
            ->where('user_id', $request->user()->id);

        if ($withTrashed) {
            $query->withTrashed();
        }

        $thread = $query->first();

        if (! $thread) {
            abort(Response::HTTP_NOT_FOUND, 'Chat not found.');
        }

        return $thread;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeThread(AiChatThread $thread, bool $withMessages = false): array
    {
        $payload = [
            'id' => $thread->id,
            'title' => $thread->title,
            'organization_id' => $thread->organization_id,
            'pinned' => $thread->pinned_at !== null,
            'pinned_at' => optional($thread->pinned_at)?->toIso8601String(),
            'last_message_at' => optional($thread->last_message_at)?->toIso8601String(),
            'updated_at' => optional($thread->updated_at)?->toIso8601String(),
            'created_at' => optional($thread->created_at)?->toIso8601String(),
            'deleted_at' => optional($thread->deleted_at)?->toIso8601String(),
            'trashed' => $thread->trashed(),
            'permanently_deletes_at' => optional($thread->permanentlyDeletesAt())?->toIso8601String(),
            'trash_retention_days' => AiChatThread::TRASH_RETENTION_DAYS,
        ];

        if ($withMessages) {
            $payload['messages'] = $thread->messages
                ->map(fn (AiChatMessage $m) => [
                    'id' => $m->id,
                    'role' => $m->role,
                    'content' => $m->content,
                    'created_at' => optional($m->created_at)?->toIso8601String(),
                ])
                ->values()
                ->all();
        }

        return $payload;
    }

    private function titleFromMessage(string $message): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $message) ?? $message);

        return Str::limit($clean !== '' ? $clean : 'New chat', 60, '…');
    }
}
