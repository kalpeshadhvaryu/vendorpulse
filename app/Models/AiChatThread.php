<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AiChatThread extends Model
{
    use HasUuidPrimaryKey, SoftDeletes;

    /** Soft-deleted chats are permanently removed after this many days. */
    public const TRASH_RETENTION_DAYS = 30;

    /** Max threads returned in the active list API. */
    public const LIST_LIMIT = 80;

    /** Max soft-deleted threads returned in trash. */
    public const TRASH_LIST_LIMIT = 40;

    protected $fillable = [
        'user_id',
        'organization_id',
        'title',
        'pinned_at',
        'last_message_at',
    ];

    protected function casts(): array
    {
        return [
            'pinned_at' => 'datetime',
            'last_message_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AiChatMessage::class)->orderBy('created_at')->orderBy('id');
    }

    public function permanentlyDeletesAt(): ?\Carbon\CarbonInterface
    {
        if ($this->deleted_at === null) {
            return null;
        }

        return $this->deleted_at->copy()->addDays(self::TRASH_RETENTION_DAYS);
    }
}
