<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ChatPushSubscription;
use App\Services\ChatPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class ChatPushController extends Controller
{
    public function config(ChatPushService $push): JsonResponse
    {
        return response()->json(['enabled' => $push->enabled(), 'public_key' => $push->enabled() ? config('chat_push.public_key') : null]);
    }

    public function store(Request $request, ChatPushService $push): JsonResponse
    {
        abort_unless($push->enabled(), 503, 'ارسال اعلان هنوز فعال نشده است.');
        $token = $request->user()->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken, 403);
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:2048'],
            'keys.p256dh' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{87}$/'],
            'keys.auth' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{22}$/'],
        ]);
        if (! $push->validEndpoint($data['endpoint'])) {
            throw ValidationException::withMessages(['endpoint' => 'نشانی سرویس اعلان معتبر نیست.']);
        }
        ChatPushSubscription::query()->updateOrCreate(['endpoint_hash' => hash('sha256', $data['endpoint'])], [
            'user_id' => $request->user()->id,
            'personal_access_token_id' => $token->id,
            'endpoint' => $data['endpoint'],
            'public_key' => $data['keys']['p256dh'],
            'auth_token' => $data['keys']['auth'],
        ]);

        return response()->json(['subscribed' => true]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:2048']]);
        $token = $request->user()->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken, 403);
        ChatPushSubscription::query()->where('user_id', $request->user()->id)
            ->where('personal_access_token_id', $token->id)
            ->where('endpoint_hash', hash('sha256', $data['endpoint']))->delete();

        return response()->json(['subscribed' => false]);
    }
}
