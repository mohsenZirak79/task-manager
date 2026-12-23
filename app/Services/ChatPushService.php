<?php

namespace App\Services;

use App\Models\ChatPushSubscription;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

class ChatPushService
{
    public function enabled(): bool
    {
        return filled(config('chat_push.public_key')) && filled(config('chat_push.private_key'))
            && filled(config('chat_push.subject'));
    }

    public function validEndpoint(string $endpoint): bool
    {
        if (! filter_var($endpoint, FILTER_VALIDATE_URL) || preg_match('/[\\\\\s]/', $endpoint)) {
            return false;
        }
        $url = parse_url($endpoint);
        if (! $url || ($url['scheme'] ?? '') !== 'https' || isset($url['user'])
            || isset($url['pass']) || isset($url['fragment']) || ($url['port'] ?? 443) !== 443) {
            return false;
        }
        $host = strtolower($url['host'] ?? '');

        return in_array($host, ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com'], true)
            || str_ends_with($host, '.push.apple.com') || str_ends_with($host, '.notify.windows.com');
    }

    public function send(int $messageId): void
    {
        if (! $this->enabled()) {
            return;
        }
        $message = DB::table('chat_messages')->find($messageId);
        if (! $message || Carbon::parse($message->created_at)->lt(now()->subMinutes(5))) {
            return;
        }
        $push = new WebPush(['VAPID' => [
            'subject' => config('chat_push.subject'),
            'publicKey' => config('chat_push.public_key'),
            'privateKey' => config('chat_push.private_key'),
        ]], ['TTL' => 300, 'urgency' => 'normal'], 5, ['allow_redirects' => false, 'connect_timeout' => 3]);
        $payload = json_encode(['type' => 'chat', 'conversation_id' => $message->conversation_id], JSON_THROW_ON_ERROR);
        $subscriptions = ChatPushSubscription::query()->select('chat_push_subscriptions.*')
            ->join('chat_members', 'chat_members.user_id', '=', 'chat_push_subscriptions.user_id')
            ->join('users', 'users.id', '=', 'chat_push_subscriptions.user_id')
            ->join('personal_access_tokens as tokens', 'tokens.id', '=', 'chat_push_subscriptions.personal_access_token_id')
            ->where('chat_members.conversation_id', $message->conversation_id)
            ->where('chat_members.user_id', '!=', $message->sender_id)
            ->where('chat_members.last_read_message_id', '<', $messageId)
            ->where('users.is_active', true)->whereNull('users.deleted_at')
            ->where(fn ($query) => $query->whereNull('tokens.expires_at')->orWhere('tokens.expires_at', '>', now()));
        if ($expiration = config('sanctum.expiration')) {
            $subscriptions->where('tokens.created_at', '>', now()->subMinutes((int) $expiration));
        }
        foreach ($subscriptions->lazyById(50, 'chat_push_subscriptions.id', 'id') as $subscription) {
            try {
                if (! $this->validEndpoint($subscription->endpoint)) {
                    continue;
                }
                $report = $push->sendOneNotification(new Subscription(
                    $subscription->endpoint, $subscription->public_key, $subscription->auth_token, 'aes128gcm',
                ), $payload);
                if ($report->isSubscriptionExpired()) {
                    $subscription->delete();
                } elseif (! $report->isSuccess()) {
                    Log::warning('Chat push delivery failed.', ['subscription_id' => $subscription->id]);
                }
            } catch (\Throwable) {
                // Endpoint URLs and browser encryption keys must not be logged.
                Log::warning('Chat push delivery failed.', ['subscription_id' => $subscription->id]);
            }
        }
    }
}
