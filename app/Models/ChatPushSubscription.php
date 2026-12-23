<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChatPushSubscription extends Model
{
    protected $fillable = ['user_id', 'personal_access_token_id', 'endpoint_hash', 'endpoint', 'public_key', 'auth_token'];

    protected $hidden = ['endpoint', 'public_key', 'auth_token', 'endpoint_hash'];

    protected function casts(): array
    {
        return ['endpoint' => 'encrypted', 'public_key' => 'encrypted', 'auth_token' => 'encrypted'];
    }
}
