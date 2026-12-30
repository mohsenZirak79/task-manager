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
                'is_personal' => $chat->isPersonal(),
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
            'is_personal' => $chat->isPersonal(),
            'members' => $chat->members->map->only(['id', 'first_name', 'last_name', 'gender']),
        ]);
    }

    public function personal(Request $request): JsonResponse
    {
        return response()->json(['id' => $this->personalChat($request->user()->id)->id]);
    }

    private function personalChat(int $userId): ChatConversation
    {
        return DB::transaction(function () use ($userId): ChatConversation {
            $chat = ChatConversation::query()->createOrFirst(['direct_key' => 'saved:'.$userId]);
            if ($chat->wasRecentlyCreated) {
                $chat->members()->attach($userId);
            }

            return $chat;
        });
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

        return response()->json([
            'items' => $items->reverse()->values(),
            'before' => $rows->count() > 50 ? $items->last()->id : null,
            'pinned_message' => $chat->pinnedMessage?->only(['id', 'body']),
        ]);
    }

    public function send(Request $request, int $conversation): JsonResponse
    {
        $chat = $this->conversations($request)->findOrFail($conversation);
        $input = $request->validate([
            'body' => ['required', 'string', 'max:4000'],
            'reply_to_id' => ['nullable', 'integer', Rule::exists('chat_messages', 'id')->where('conversation_id', $chat->id)],
            'mention_user_ids' => ['nullable', 'array', 'list', 'max:9'],
            'mention_user_ids.*' => ['required', 'integer', 'distinct', Rule::notIn([$request->user()->id]),
                Rule::exists('chat_members', 'user_id')->where('conversation_id', $chat->id)],
        ]);
        if ($chat->direct_key !== null && ! empty($input['mention_user_ids'])) {
            throw ValidationException::withMessages(['mention_user_ids' => 'منشن در گفتگوهای گروهی در دسترس است.']);
        }

        return $this->deliver($chat, $request->user()->id, [
            'body' => trim($input['body']),
            'reply_to_id' => $input['reply_to_id'] ?? null,
            'mention_user_ids' => array_map('intval', $input['mention_user_ids'] ?? []),
            'is_forwarded' => false,
        ]);
    }

    public function forward(Request $request, int $conversation, int $message): JsonResponse
    {
        $chat = $this->conversations($request)->findOrFail($conversation);
        $source = ChatMessage::where('conversation_id', $chat->id)->findOrFail($message);
        $input = $request->validate([
            'personal' => ['sometimes', 'prohibits:target_id', 'accepted'],
            'target_id' => ['required_without:personal', 'integer', 'min:1'],
        ]);
        $userId = $request->user()->id;
        $destination = isset($input['personal'])
            ? $this->personalChat($userId)
            : $this->conversations($request)->findOrFail($input['target_id']);

        return $this->deliver($destination, $userId, ['body' => $source->body, 'is_forwarded' => true]);
    }

    public function deleteMessage(Request $request, int $conversation, int $message): JsonResponse
    {
        $chat = $this->conversations($request)->findOrFail($conversation);
        DB::transaction(function () use ($chat, $message, $request): void {
            $locked = ChatConversation::lockForUpdate()->findOrFail($chat->id);
            $row = ChatMessage::where('conversation_id', $locked->id)->findOrFail($message);
            abort_unless($row->sender_id === $request->user()->id, 403);
            $row->delete();
            if ($locked->last_message_id === $row->id) {
                $locked->last_message_id = ChatMessage::where('conversation_id', $locked->id)->max('id');
            }
            $locked->message_revision++;
            $locked->save();
        });

        return response()->json(['ok' => true]);
    }

    public function pin(Request $request, int $conversation): JsonResponse
    {
        $chat = $this->conversations($request)->findOrFail($conversation);
        $input = $request->validate(['message_id' => ['present', 'nullable', 'integer', 'min:1']]);
        DB::transaction(function () use ($chat, $input): void {
            $locked = ChatConversation::lockForUpdate()->findOrFail($chat->id);
            $id = $input['message_id'];
            if ($id !== null) {
                $id = ChatMessage::where('conversation_id', $locked->id)->findOrFail($id)->id;
            }
            if ($locked->pinned_message_id !== $id) {
                $locked->pinned_message_id = $id;
                $locked->message_revision++;
                $locked->save();
            }
        });

        return response()->json(['ok' => true]);
    }

    private function deliver(ChatConversation $chat, int $userId, array $attributes): JsonResponse
    {
        $message = DB::transaction(function () use ($chat, $attributes, $userId): ChatMessage {
            $locked = ChatConversation::lockForUpdate()->findOrFail($chat->id);
            if (isset($attributes['reply_to_id']) && ! ChatMessage::where('conversation_id', $locked->id)->whereKey($attributes['reply_to_id'])->exists()) {
                throw ValidationException::withMessages(['reply_to_id' => 'پیام اصلی دیگر در گفتگو وجود ندارد.']);
            }
            $message = ChatMessage::create([
                ...$attributes, 'conversation_id' => $locked->id, 'sender_id' => $userId,
            ]);
            $locked->update(['last_message_id' => $message->id]);

            return $message;
        });

        if (! $chat->isPersonal() && app(ChatPushService::class)->enabled()) {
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
                    $current = hash('sha256', (clone $query)->orderBy('id')->get(['id', 'last_message_id', 'message_revision'])->toJson());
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
