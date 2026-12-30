<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ChatConversation extends Model
{
    protected $fillable = ['title', 'direct_key', 'last_message_id', 'pinned_message_id'];

    public function isPersonal(): bool
    {
        return str_starts_with($this->direct_key ?? '', 'saved:');
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'chat_members', 'conversation_id')->withPivot('last_read_message_id');
    }

    public function lastMessage(): HasOne
    {
        return $this->hasOne(ChatMessage::class, 'id', 'last_message_id');
    }

    public function pinnedMessage(): HasOne
    {
        return $this->hasOne(ChatMessage::class, 'id', 'pinned_message_id');
    }
}
