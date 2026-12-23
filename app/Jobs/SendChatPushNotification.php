<?php

namespace App\Jobs;

use App\Services\ChatPushService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendChatPushNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $messageId) {}

    public function handle(ChatPushService $push): void
    {
        $push->send($this->messageId);
    }
}
