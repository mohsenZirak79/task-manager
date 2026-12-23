<?php

namespace Tests\Feature;

use App\Jobs\SendChatPushNotification;
use App\Models\ChatPushSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChatPushTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['chat_push.public_key' => 'public', 'chat_push.private_key' => 'private', 'chat_push.subject' => 'mailto:test@example.test']);
    }

    public function test_subscription_is_encrypted_bound_to_current_token_and_revoked_on_logout(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test');
        $url = '/api/v1/chat/push/subscriptions';
        $data = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/test-subscription', 'keys' => ['p256dh' => str_repeat('A', 87), 'auth' => str_repeat('B', 22)]];
        $this->postJson($url, $data)->assertUnauthorized();
        $this->withToken($token->plainTextToken);
        $this->getJson('/api/v1/chat/push/config')->assertOk()->assertExactJson(['enabled' => true, 'public_key' => 'public']);
        foreach (['https://127.0.0.1/a', 'http://fcm.googleapis.com/a', 'https://fcm.googleapis.com.evil.test/a', 'https://fcm.googleapis.com:8443/a'] as $endpoint) {
            $this->postJson($url, [...$data, 'endpoint' => $endpoint])->assertUnprocessable()->assertJsonValidationErrors('endpoint');
        }
        $this->postJson($url, $data)->assertOk()->assertExactJson(['subscribed' => true]);
        $this->postJson($url, $data)->assertOk();
        $this->assertDatabaseCount('chat_push_subscriptions', 1);
        $subscription = ChatPushSubscription::firstOrFail();
        $this->assertSame($user->id, $subscription->user_id);
        $this->assertSame($token->accessToken->id, $subscription->personal_access_token_id);
        $this->assertSame($data['endpoint'], $subscription->endpoint);
        $this->assertNotSame($data['endpoint'], DB::table('chat_push_subscriptions')->value('endpoint'));
        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertDatabaseCount('chat_push_subscriptions', 0);
    }

    public function test_chat_message_queues_push_only_for_successful_send(): void
    {
        Queue::fake();
        [$sender, $recipient, $outsider] = User::factory()->count(3)->create()->all();
        Sanctum::actingAs($sender);
        $id = $this->postJson('/api/v1/chat/conversations', ['member_ids' => [$recipient->id]])->assertCreated()->json('id');
        $message = $this->postJson("/api/v1/chat/conversations/$id/messages", ['body' => 'پیام'])
            ->assertCreated()->json('item.id');
        Queue::assertPushedOn('chat-push', SendChatPushNotification::class, fn ($job) => $job->messageId === $message);
        Sanctum::actingAs($outsider);
        $this->postJson("/api/v1/chat/conversations/$id/messages", ['body' => 'غیرمجاز'])->assertNotFound();
        Queue::assertPushed(SendChatPushNotification::class, 1);
    }
}
