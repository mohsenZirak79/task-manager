<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\SendChatPushNotification;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\ChatPushService;
use App\Support\ListFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ChatController extends Controller
{
    // The production PHP pool has five workers. Reserve capacity for regular API calls.
    private const STREAM_SLOTS = 2;

    private function conversations(Request $request): Builder
    {
        return ChatConversation::whereHas('members', fn (Builder $users) => $users->whereKey($request->user()->id));
    }

    public function users(Request $request): JsonResponse
    {
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        $users = User::query()->where('is_active', true)->whereKeyNot($request->user()->id);
        if ($search = trim($filters['search'] ?? '')) {
            ListFilters::fullName($users, $search);
        }

        return response()->json($users->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->simplePaginate(20, ['id', 'first_name', 'last_name', 'gender']));
    }

    private function unreadMessages(int $actorId): \Illuminate\Database\Query\Builder
    {
        return DB::table('chat_messages')
            ->join('chat_members', 'chat_members.conversation_id', '=', 'chat_messages.conversation_id')
            ->where('chat_members.user_id', $actorId)
            ->where(fn ($sender) => $sender->where('sender_id', '!=', $actorId)->orWhereNull('sender_id'))
            ->whereColumn('chat_messages.id', '>', 'chat_members.last_read_message_id');
    }

    public function unread(Request $request): JsonResponse
    {
        return response()->json(['has_unread' => $this->unreadMessages($request->user()->id)->exists()]);
    }

    public function index(Request $request): JsonResponse
    {
        $actorId = $request->user()->id;
        $conversations = $this->conversations($request)
            ->with(['members:id,first_name,last_name,gender', 'lastMessage'])
            ->select('chat_conversations.*')->selectSub(
                $this->unreadMessages($actorId)->selectRaw('COUNT(*)')
                    ->whereColumn('chat_messages.conversation_id', 'chat_conversations.id'),
                'unread_count',
            )
            ->orderByDesc('last_message_id')->orderByDesc('id')->simplePaginate(30)
            ->through(fn (ChatConversation $chat) => [
                'id' => $chat->id,
                'title' => $chat->title,
                'members' => $chat->members->map->only(['id', 'first_name', 'last_name', 'gender']),
                'last_message' => $chat->lastMessage?->only(['id', 'sender_id', 'body', 'created_at']),
                'unread_count' => (int) $chat->unread_count,
            ]);

        return response()->json($conversations);
    }

    public function store(Request $request): JsonResponse
    {
        $actorId = $request->user()->id;
        $input = $request->validate([
            'member_ids' => ['required', 'array', 'list', 'min:1', 'max:9'],
            'member_ids.*' => ['required', 'integer', 'distinct', Rule::notIn([$actorId]),
                Rule::exists('users', 'id')->where('is_active', true)->whereNull('deleted_at')],
            'title' => ['nullable', 'string', 'max:100'],
        ]);
        $ids = array_map('intval', [$actorId, ...$input['member_ids']]);
        sort($ids);
        $direct = count($ids) === 2;
        if (! $direct && trim($input['title'] ?? '') === '') {
            throw ValidationException::withMessages(['title' => 'نام گفتگو را وارد کنید.']);
        }
        $chat = DB::transaction(function () use ($direct, $ids, $input): ChatConversation {
            $chat = $direct
                ? ChatConversation::query()->createOrFirst(['direct_key' => implode(':', $ids)])
                : ChatConversation::create(['title' => trim($input['title'])]);
            if ($chat->wasRecentlyCreated) {
                $chat->members()->attach($ids);
            }

            return $chat;
        });

        return response()->json(['id' => $chat->id], $chat->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Request $request, int $conversation): JsonResponse
    {
        $chat = $this->conversations($request)->with('members:id,first_name,last_name,gender')->findOrFail($conversation);

        return response()->json([
            'id' => $chat->id,
            'title' => $chat->title,
            'members' => $chat->members->map->only(['id', 'first_name', 'last_name', 'gender']),
        ]);
    }

    public function messages(Request $request, int $conversation): JsonResponse
    {
        $chat = $this->conversations($request)->findOrFail($conversation);
        $input = $request->validate(['before' => ['nullable', 'integer', 'min:1']]);
        $rows = ChatMessage::where('conversation_id', $chat->id)
            ->when($input['before'] ?? null, fn ($query, $before) => $query->where('id', '<', $before))
            ->with(['sender:id,first_name,last_name,gender', 'replyTo:id,sender_id,body', 'replyTo.sender:id,first_name,last_name'])
            ->orderByDesc('id')->limit(51)->get();
        $items = $rows->take(50);

        return response()->json(['items' => $items->reverse()->values(), 'before' => $rows->count() > 50 ? $items->last()->id : null]);
    }

    public function send(Request $request, int $conversation): JsonResponse
    {
        $chat = $this->conversations($request)->findOrFail($conversation);
        $input = $request->validate([
            'body' => ['required', 'string', 'max:4000'],
            'reply_to_id' => ['nullable', 'integer', Rule::exists('chat_messages', 'id')->where('conversation_id', $chat->id)],
        ]);
        $message = DB::transaction(function () use ($chat, $input, $request): ChatMessage {
            $locked = ChatConversation::lockForUpdate()->findOrFail($chat->id);
            $message = ChatMessage::create([
                'conversation_id' => $locked->id, 'sender_id' => $request->user()->id, 'body' => trim($input['body']),
                'reply_to_id' => $input['reply_to_id'] ?? null,
            ]);
            $locked->update(['last_message_id' => $message->id]);

            return $message;
        });

        if (app(ChatPushService::class)->enabled()) {
            try {
                SendChatPushNotification::dispatch($message->id)->onQueue('chat-push');
            } catch (\Throwable) {
                Log::warning('Chat push could not be queued.', ['message_id' => $message->id]);
            }
        }

        return response()->json(['item' => $message->load(['sender:id,first_name,last_name,gender', 'replyTo:id,sender_id,body', 'replyTo.sender:id,first_name,last_name'])], 201);
    }

    public function read(Request $request, int $conversation): JsonResponse
    {
        $chat = $this->conversations($request)->findOrFail($conversation);
        $input = $request->validate(['message_id' => ['required', 'integer', 'min:1']]);
        ChatMessage::where('conversation_id', $chat->id)->findOrFail($input['message_id']);
        DB::table('chat_members')->where('conversation_id', $chat->id)->where('user_id', $request->user()->id)
            ->where('last_read_message_id', '<', $input['message_id'])
            ->update(['last_read_message_id' => $input['message_id']]);

        return response()->json(['ok' => true]);
    }

    public function stream(Request $request): StreamedResponse
    {
        $query = $this->conversations($request);
        $userLock = Cache::lock('chat-stream:user:'.$request->user()->id, 16);
        abort_unless($userLock->get(), 409);

        $slot = null;
        for ($index = 0; $index < self::STREAM_SLOTS; $index++) {
            $candidate = Cache::lock('chat-stream:slot:'.$index, 16);
            if ($candidate->get()) {
                $slot = $candidate;
                break;
            }
        }
        if ($slot === null) {
            $userLock->release();
            abort(503);
        }

        $stream = function () use ($query, $userLock, $slot): void {
            try {
                $revision = null;
                $end = microtime(true) + 12;
                while (! connection_aborted() && microtime(true) < $end) {
                    $current = hash('sha256', (clone $query)->orderBy('id')->pluck('last_message_id', 'id')->toJson());
                    if ($revision !== $current) {
                        echo "data: {$current}\n\n";
                        $revision = $current;
                    } else {
                        echo ": heartbeat\n\n";
                    }
                    if (ob_get_level() > 0) {
                        ob_flush();
                    }
                    flush();
                    usleep(750000);
                }
            } finally {
                $slot->release();
                $userLock->release();
            }
        };

        return response()->stream($stream, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
