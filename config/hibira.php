<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Realtime (Channels)
    |--------------------------------------------------------------------------
    |
    | The app ID, key and secret from your app page on https://hibira.io.
    | The host is the WebSocket host shown there: ws.hibira.io for the
    | default cluster, or ws-<cluster>.hibira.io for apps in another region.
    |
    */

    'app_id' => env('HIBIRA_APP_ID'),
    'key' => env('HIBIRA_APP_KEY'),
    'secret' => env('HIBIRA_APP_SECRET'),

    'host' => env('HIBIRA_HOST', 'ws.hibira.io'),
    'port' => (int) env('HIBIRA_PORT', 443),
    'scheme' => env('HIBIRA_SCHEME', 'https'),

    // Extra pusher-php-server options and Guzzle client options.
    'options' => [],
    'client_options' => [],

    /*
    |--------------------------------------------------------------------------
    | Chunking
    |--------------------------------------------------------------------------
    |
    | An event bigger than max_bytes is split into "hibira:chunk" events that
    | useAgentStream() and the echo.js stub join back together. 4096 is the
    | Free plan's per-event limit; raise it to your plan's (10240 on Hobby and
    | Starter) to split less.
    |
    | events: "ai" splits only Laravel AI SDK stream events (tool results are
    | often bigger than 4 KB), "all" every event (your listeners then need the
    | echo.js joiner), "off" none.
    |
    */

    'chunking' => [
        'events' => env('HIBIRA_CHUNK_EVENTS', 'ai'),
        'max_bytes' => (int) env('HIBIRA_MAX_EVENT_BYTES', 4096),
    ],

    /*
    |--------------------------------------------------------------------------
    | Laravel AI SDK
    |--------------------------------------------------------------------------
    |
    | With laravel/ai installed, the private channels of
    | Hibira\Laravel\Ai\AgentChannel (hibira-ai.user.{id} and
    | hibira-ai.conversation.{id}) are authorized for their owners.
    |
    */

    'ai' => [
        'channels' => env('HIBIRA_AI_CHANNELS', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Push notifications
    |--------------------------------------------------------------------------
    |
    | From the app page → Push notifications. The endpoint is the push API
    | base URL shown there.
    |
    | token_route serves Beams user tokens to your signed-in users' devices
    | (for setUserId in the web, Android and iOS SDKs). It is off until you
    | set a path such as "push/user-token".
    |
    */

    'push' => [
        'instance_id' => env('HIBIRA_PUSH_INSTANCE_ID'),
        'secret_key' => env('HIBIRA_PUSH_SECRET_KEY'),
        'endpoint' => env('HIBIRA_PUSH_ENDPOINT', 'https://ws.hibira.io'),

        'token_route' => env('HIBIRA_PUSH_TOKEN_ROUTE'),
        'token_middleware' => ['web', 'auth'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Chat
    |--------------------------------------------------------------------------
    |
    | HibiraChat (the Chat API) needs only the credentials above. routes adds
    | two endpoints for your signed-in users:
    |
    |   GET  hibira/chat/token      a Chat API user token (UI kits, web chat)
    |   POST hibira/chat/user-auth  pusher.signin(), so chat.* events arrive
    |
    | api_middleware adds the same two under api/ for mobile apps that sign in
    | with a token, for example ['api', 'auth:sanctum'].
    |
    */

    'chat' => [
        'routes' => env('HIBIRA_CHAT_ROUTES', false),
        'prefix' => 'hibira/chat',
        'middleware' => ['web', 'auth'],
        'api_middleware' => [],
        'token_ttl' => (int) env('HIBIRA_CHAT_TOKEN_TTL', 3600),
        'timeout' => 15,
    ],

    /*
    |--------------------------------------------------------------------------
    | Waiting rooms
    |--------------------------------------------------------------------------
    |
    | Route::middleware('hibira.waiting:presale') sends visitors without a
    | pass to the hosted waiting page of the "presale" room. Create rooms with
    | php artisan hibira:waiting-room presale create --rate=300.
    |
    | enabled: false lets every request through (local development).
    | previous_secret: during a secret rotation, passes signed with the old
    | secret stay valid until they expire if you put it here.
    | page_host: where the hosted waiting page lives (default: the host above).
    |
    */

    'waiting_rooms' => [
        'enabled' => env('HIBIRA_WAITING_ROOMS', true),
        'previous_secret' => env('HIBIRA_PREVIOUS_APP_SECRET'),
        'page_host' => env('HIBIRA_WAITING_ROOM_HOST'),
        // Let visitors without a pass through when the waiting page doesn't
        // answer within fail_open_timeout seconds (or answers with a 5xx).
        'fail_open' => env('HIBIRA_WAITING_ROOM_FAIL_OPEN', false),
        'fail_open_timeout' => env('HIBIRA_WAITING_ROOM_FAIL_OPEN_TIMEOUT', 1.5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Webhooks
    |--------------------------------------------------------------------------
    |
    | Set a path such as "hibira/webhook" to receive webhooks there. Each
    | event is dispatched as Hibira\Laravel\Events\WebhookReceived after the
    | signature is checked. Add the full URL on the app page → Webhooks.
    |
    */

    'webhooks' => [
        'path' => env('HIBIRA_WEBHOOK_PATH'),
        'middleware' => [],
    ],

];
