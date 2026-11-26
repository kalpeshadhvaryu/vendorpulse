<?php

namespace App\Console\Commands;

use App\Models\AiChatThread;
use Illuminate\Console\Command;

class PruneAiChatThreadsCommand extends Command
{
    protected $signature = 'ai:prune-chat-threads
                            {--days=30 : Permanently delete soft-deleted chats older than this many days}
                            {--dry-run : Count only}';

    protected $description = 'Permanently delete soft-deleted AI chat threads after the retention window (default 30 days)';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = now()->subDays($days);

        $query = AiChatThread::onlyTrashed()->where('deleted_at', '<', $cutoff);
        $count = (clone $query)->count();

        $this->info("Permanent purge window: {$days} days. Cutoff: {$cutoff->toIso8601String()}. Eligible: {$count}.");

        if ($dryRun || $count === 0) {
            return self::SUCCESS;
        }

        $deleted = 0;
        $query->orderBy('deleted_at')->chunkById(100, function ($threads) use (&$deleted): void {
            foreach ($threads as $thread) {
                $thread->forceDelete();
                $deleted++;
            }
        });

        $this->info("Permanently deleted {$deleted} chat thread(s).");

        return self::SUCCESS;
    }
}
