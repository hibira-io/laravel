<?php

namespace Hibira\Laravel\Http\Controllers;

use Hibira\Laravel\Chat\Chat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * POST hibira/chat/user-auth: signs the realtime connection in as the
 * signed-in user (pusher.signin()), so it receives chat.* events. Use it as
 * pusher-js's userAuthentication endpoint.
 */
class ChatSignInController extends Controller
{
    public function __invoke(Request $request, Chat $chat): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $socketId = (string) $request->input('socket_id', '');
        abort_unless((bool) preg_match('/^\d+\.\d+$/', $socketId), 422, 'Invalid socket_id.');

        $name = ChatUser::name($user);

        return new JsonResponse($chat->signIn($socketId, ChatUser::id($user), $name === null ? [] : ['name' => $name]));
    }
}
