<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChatTest extends TestCase
{
    use RefreshDatabase;

    public function test_stream_capacity_leaves_regular_requests_available(): void
    {
        $actor = User::factory()->create();
        Sanctum::actingAs($actor);
        $first = Cache::lock('chat-stream:slot:0', 16);
        $second = Cache::lock('chat-stream:slot:1', 16);
        $this->assertTrue($first->get());
        $this->assertTrue($second->get());
        $this->getJson('/api/v1/chat/stream')->assertServiceUnavailable();
        $this->getJson('/api/v1/chat/conversations')->assertOk();
        $this->assertTrue(Cache::lock('chat-stream:user:'.$actor->id, 16)->get());
    }

    public function test_direct_chat_is_unique_and_hidden_from_non_members(): void
    {
        $url = '/api/v1/chat/conversations';
        $this->getJson($url)->assertUnauthorized();
        [$alice, $bob, $outsider] = User::factory()->count(3)->create()->all();

        Sanctum::actingAs($alice);
        $id = $this->postJson($url, ['member_ids' => [$bob->id]])->assertCreated()->json('id');
        $message = $this->postJson("$url/$id/messages", ['body' => 'سلام'])
            ->assertCreated()->assertJsonPath('item.sender_id', $alice->id)->json('item.id');

        Sanctum::actingAs($bob);
        $this->postJson($url, ['member_ids' => [$alice->id]])->assertOk()->assertJsonPath('id', $id);
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.unread_count', 1);
        $this->getJson('/api/v1/chat/unread')->assertOk()->assertJsonPath('has_unread', true);
        $this->getJson("$url/$id/messages")->assertOk()->assertJsonPath('items.0.body', 'سلام');
        $this->postJson("$url/$id/messages", ['body' => 'سلام 😊', 'reply_to_id' => $message])
            ->assertCreated()->assertJsonPath('item.reply_to.id', $message);
        $this->postJson("$url/$id/read", ['message_id' => $message])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.unread_count', 0);
        $this->getJson('/api/v1/chat/unread')->assertOk()->assertJsonPath('has_unread', false);

        Sanctum::actingAs($outsider);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("$url/$id")->assertNotFound();
        $this->getJson("$url/$id/messages")->assertNotFound();
        $this->postJson("$url/$id/messages", ['body' => 'hello'])->assertNotFound();
        $this->postJson("$url/$id/read", ['message_id' => $message])->assertNotFound();
    }

    public function test_group_chat_requires_a_title_and_rejects_cross_chat_read_receipts(): void
    {
        [$alice, $bob, $charlie, $inactive] = User::factory()->count(4)->create()->all();
        $inactive->update(['is_active' => false]);
        Sanctum::actingAs($alice);
        $url = '/api/v1/chat/conversations';
        $this->postJson($url, ['member_ids' => [$inactive->id]])->assertUnprocessable();
        $members = ['member_ids' => [$bob->id, $charlie->id]];
        $this->postJson($url, $members)->assertUnprocessable()->assertJsonValidationErrors('title');
        $group = $this->postJson($url, [...$members, 'title' => 'تیم'])
            ->assertCreated()->json('id');
        $direct = $this->postJson($url, ['member_ids' => [$bob->id]])->assertCreated()->json('id');
        $message = $this->postJson("$url/$direct/messages", ['body' => 'خصوصی'])
            ->assertCreated()->json('item.id');
        $this->postJson("$url/$group/read", ['message_id' => $message])->assertNotFound();
        $this->postJson("$url/$group/messages", ['body' => 'پاسخ', 'reply_to_id' => $message])
            ->assertUnprocessable()->assertJsonValidationErrors('reply_to_id');
        Sanctum::actingAs($charlie);
        $this->getJson("$url/$group")->assertOk()->assertJsonCount(3, 'members');
        $this->getJson("$url/$direct/messages")->assertNotFound();
        $this->postJson("$url/$group/messages", ['body' => '   '])->assertUnprocessable();
    }
}
