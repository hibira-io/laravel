# Changelog

## 0.9.0 (Preview: customer-managed chat)

- Chat: `HIBIRA_CHAT_DRIVER=local` keeps conversations, members, messages,
  read receipts, reactions, mentions and attachments in your own database
  through Eloquent (PHP 8.1+, Laravel 10+). `php artisan hibira:chat:install
  --driver=local` publishes one additive migration; `php artisan migrate`
  adds the `chat_*` tables (prefix and connection configurable).
- Chat: REST routes under `/api/chat` for your signed-in users, following
  hibira-io/chat-ui spec v1.1 (sync with `after` + `since_rev`, history,
  idempotent send with `client_id`, edit, delete, reactions, read, typing,
  search, members, attachments), with the spec's error shape and rate limits.
- Chat: channel auth for `private-chat.{id}` (members) and
  `private-chat-user.{id}` registered automatically.
- Chat: transactional outbox (`chat_outbox`): hints are written with the
  change and published after the response, from a queue job or by
  `php artisan hibira:chat:outbox [--loop]`, with leases, exponential backoff
  and dead letters (`--retry-dead`). `php artisan hibira:chat:status` shows
  the backlog.
- Chat: `IdentityResolver` (any user key type) and `TenantResolver`
  (tenant-scoped queries) hooks, and a `hibira-chat` Gate for your own rules.
- The managed driver (Hibira Chat API) is unchanged and stays the default.

## 0.8.0

- Chat: `Hibira::chat()` (and the `HibiraChat` facade) is a client for the
  Hibira Chat API: conversations, members (`syncMembers()` adds and removes
  in one call), messages, system messages, read receipts, a user's inbox and
  usage. `userToken()` signs a chat user token and `signIn()` answers
  `pusher.signin`, both locally with the app secret; `clientUrl()` is where
  browsers call the Chat API themselves with that token.
- Chat: `php artisan hibira:install --chat` turns on two routes for signed-in
  users, `GET hibira/chat/token` and `POST hibira/chat/user-auth`, plus an
  optional `api/` copy for mobile apps (`chat.api_middleware`, for example
  `['api', 'auth:sanctum']`).
- Chat: the `HasHibiraChat` trait gives a user model `hibiraChatToken()`,
  `hibiraConversations()`, `startHibiraChat()` (one direct conversation per
  set of people) and `sendHibiraChatMessage()`.
- Chat: notifications can post to a conversation through the `hibira-chat`
  channel with `HibiraChatMessage`.

## 0.7.0

- Waiting rooms: `HIBIRA_WAITING_ROOM_FAIL_OPEN=true` lets visitors
  without a pass through when the waiting page doesn't answer within
  `HIBIRA_WAITING_ROOM_FAIL_OPEN_TIMEOUT` seconds (default 1.5; a timeout,
  network error or 5xx), instead of sending them to a page that won't load.
  One check per room, kept 15 seconds (`WaitingRooms::reachable()`). The
  request gets `hibira_fail_open = true` and no pass.

## 0.6.0

- `hibira:check` (and `hibira:doctor`) now connects to the WebSocket the
  way a browser on `APP_URL` would. It fails when that origin isn't in the
  app's Allowed origins or `HIBIRA_APP_KEY` is wrong, and names the fix.
  For a `localhost` or `127.0.0.1` `APP_URL` it also tries the other
  spelling, which browsers treat as a different site, and warns if it's
  refused. If the host can't be reached the origin check is skipped with a
  warning.
- **Upgrading:** a script that runs `hibira:check` with an `APP_URL` that
  isn't in Allowed origins now exits 1. Add the origin, or use
  `hibira:doctor --offline`.

## 0.5.0

- React and Vue starter kits (Laravel 12+): `hibira:install` writes
  `resources/js/hibira-echo.ts` and points `configureEcho()` from
  `@laravel/echo-react` / `@laravel/echo-vue` at it, so `useEcho()` and
  the other hooks work unchanged, chunked events included.
- `hibira:install --from-reverb` switches an app from Laravel Reverb: it
  replaces the Reverb Echo client and comments out the `REVERB_*` settings.
  Without the flag, the command says when the app still uses Reverb.
- `hibira:doctor` fails when an Echo client still connects to Reverb.
- README: Livewire listeners, deploying to Forge, Vapor, Laravel Cloud and
  Octane / FrankenPHP, and a 中文摘要.

## 0.4.0

- Waiting rooms: the `hibira.waiting:ROOM` middleware sends visitors
  without a pass to the hosted waiting page and lets them in with the pass
  they bring back (checked locally, kept in a cookie until it expires).
- `Hibira::waitingRoom('presale')` (and the `WaitingRoom` facade) creates,
  pauses, opens, closes, admits, posts a notice to, lists and deletes
  rooms, and verifies passes.
- `php artisan hibira:waiting-room` does the same from the command line.
- New settings: `HIBIRA_WAITING_ROOMS`, `HIBIRA_PREVIOUS_APP_SECRET`,
  `HIBIRA_WAITING_ROOM_HOST`.

## 0.3.0

- `pusher/pusher-push-notifications` is now optional (`suggest`), so
  `composer require hibira-io/laravel` works on a fresh Laravel 13 app,
  whose Guzzle 8 the Beams SDK does not support yet.
- **Upgrading:** if you send push notifications, run
  `composer require pusher/pusher-push-notifications -W`. Without it,
  `hibira:check` and `app('hibira.push')` say what to install.

## 0.2.1

- README: cover image and screenshots.

## 0.2.0

- Laravel AI SDK streaming: `$agent->broadcastOnQueue($prompt,
  AgentChannel::user($user))` streams to a private channel this package
  authorizes (`hibira-ai.user.{id}`, and `hibira-ai.conversation.{id}` for
  the conversation's owner). Read it with `useAgentStream()` from
  `@hibira-io/react` or `@hibira-io/vue` 0.2.
- The `hibira` connection splits Laravel AI stream events bigger than
  `HIBIRA_MAX_EVENT_BYTES` (4096, the Free plan's limit) into
  `hibira:chunk` events, so tool results no longer fail with "Event data
  exceeds the maximum size". `HIBIRA_CHUNK_EVENTS=all` does it for every
  event, `off` turns it off. The `echo.js` stub joins chunks for Echo
  listeners.
- `php artisan hibira:doctor` checks credentials, the broadcast connection,
  the auth route, the queue, Echo, chunking and the Laravel AI setup, and
  says how to fix each problem.
- Laravel Boost guidelines and a `hibira-realtime` skill in
  `resources/boost`, picked up by `php artisan boost:install`.

## 0.1.0

First release.

- `hibira` broadcast connection for Laravel 5.6 to 13, with no entry
  needed in `config/broadcasting.php`.
- `Hibira` and `HibiraPush` facades; `Pusher\Pusher` and
  `Pusher\PushNotifications\PushNotifications` resolve to clients pointed at
  Hibira.
- `hibira-push` notification channel and `HibiraPushMessage`.
- Optional push user token route and verified webhook route
  (`WebhookReceived` event).
- `hibira:install` and `hibira:check` commands.
