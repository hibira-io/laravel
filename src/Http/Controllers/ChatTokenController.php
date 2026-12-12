<?php

namespace Hibira\Laravel\Http\Controllers;

use Hibira\Laravel\Chat\Chat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * GET hibira/chat/token: a Chat API user token for the signed-in user, for
 * the client routes, the web chat and the iOS, Android, Flutter and React
 * Native UI kits.
 */
class ChatTokenController extends Controller
{
    public function __invoke(Request $request, Chat $chat): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $ttl = (int) config('hibira.chat.token_ttl', 3600);

        return new JsonResponse($chat->userToken(ChatUser::id($user), $ttl));
    }
}
