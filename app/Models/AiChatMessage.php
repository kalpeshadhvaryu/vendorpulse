<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiChatMessage extends Model
{
    use HasUuidPrimaryKey;

    protected $fillable = [
        'ai_chat_thread_id',
        'role',
        'content',
    ];

    public function thread(): BelongsTo
    {
        return $this->belongsTo(AiChatThread::class, 'ai_chat_thread_id');
    }
}
