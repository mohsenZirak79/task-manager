<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatMessage extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['conversation_id', 'sender_id', 'body', 'reply_to_id', 'mention_user_ids', 'is_forwarded'];

    protected function casts(): array
    {
        return ['mention_user_ids' => 'array', 'is_forwarded' => 'boolean'];
    }

    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reply_to_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
