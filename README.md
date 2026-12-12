# hibira-io/laravel

![hibira-io/laravel](.github/cover.jpg)

[![ci](https://github.com/hibira-io/laravel/actions/workflows/ci.yml/badge.svg)](https://github.com/hibira-io/laravel/actions/workflows/ci.yml)

Laravel broadcasting, push notifications, webhooks, waiting rooms, chat and
Laravel AI SDK streaming for [Hibira](https://hibira.io), set up with one
`composer require`.

Hibira speaks the Pusher Channels protocol, so Laravel's built-in `pusher`
broadcaster already works with it. This package saves the wiring: a
`hibira` broadcast connection that points at the right host, a Laravel Echo
client, a notification channel for iOS, Android and browser push, a
verified webhook route, Laravel AI SDK agent streams that fit every plan's
event size limit, and `hibira:doctor` to check the whole setup.

Supports Laravel 5.6 to 13 (PHP 7.1.3+), with pusher-php-server 3 to 7.

## Install

```sh
composer require hibira-io/laravel
php artisan hibira:install
```

`hibira:install` adds the `HIBIRA_*` settings to `.env` and `.env.example`,
sets `BROADCAST_CONNECTION=hibira` (`BROADCAST_DRIVER` before Laravel 11)
and writes the Echo client: `resources/js/echo.js` for Vite or, in older
apps, Laravel Mix, or, in the React and Vue starter kits,
`resources/js/hibira-echo.ts` for `configureEcho()` (see
[React and Vue starter kits](#react-and-vue-starter-kits)). It never
overwrites a value you already have. Moving from Reverb? See
[Coming from Reverb](#coming-from-reverb).

Copy the app ID, key and secret from your app page on
[hibira.io/portal](https://hibira.io/portal) (the free plan needs no card):

```ini
BROADCAST_CONNECTION=hibira
HIBIRA_APP_ID=your-app-id
HIBIRA_APP_KEY=your-app-key
HIBIRA_APP_SECRET=your-app-secret
HIBIRA_HOST=ws.hibira.io
```

Then check them:

```sh
php artisan hibira:check
```

It calls the Channels API with the ID and secret, then opens a WebSocket
the way a browser on `APP_URL` would, so a key typo or a missing
**Allowed origins** entry shows up before you open the page. Browsers treat
`http://localhost:8000` and `http://127.0.0.1:8000` as different sites:
when `APP_URL` is one of them, the check tries the other too and tells you
to add it if you open the app that way (`php artisan serve` prints
`http://127.0.0.1:8000`).

If your project has no `routes/channels.php` yet, run
`php artisan install:broadcasting --without-reverb --without-node` first
(Laravel 11 and later; older apps ship the file and register it with
`App\Providers\BroadcastServiceProvider`).

## Broadcasting

Nothing changes in your events. Anything that implements `ShouldBroadcast`
goes to Hibira:

```php
class OrderShipped implements ShouldBroadcast
{
    public function __construct(public Order $order) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('orders.'.$this->order->id)];
    }
}
```

Private and presence channels are authorized in `routes/channels.php` as
usual, through `/broadcasting/auth`.

To trigger without an event class, use the `Hibira` facade (the
pusher-php-server client, already pointed at Hibira):

```php
use Hibira\Laravel\Facades\Hibira;

Hibira::trigger('orders', 'order-shipped', ['id' => 1024]);
Hibira::getChannelInfo('presence-room.1', ['info' => 'user_count']);
```

Type-hinting `Pusher\Pusher` gives you the same client.

## Laravel Echo

`hibira:install` writes this `resources/js/echo.js` (with
`process.env.MIX_HIBIRA_*` instead in Laravel Mix apps):

```js
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

window.Pusher = Pusher;

window.Echo = new Echo({
    broadcaster: 'pusher',
    key: import.meta.env.VITE_HIBIRA_APP_KEY,
    cluster: 'hkg', // required by pusher-js, unused once wsHost is set
    wsHost: import.meta.env.VITE_HIBIRA_HOST ?? 'ws.hibira.io',
    wsPort: 443,
    wssPort: 443,
    forceTLS: true,
    enabledTransports: ['ws', 'wss'],
});
```

Install the client packages and import it from `resources/js/app.js`:

```sh
npm install laravel-echo pusher-js
```

```js
import './echo';

Echo.private(`orders.${orderId}`).listen('OrderShipped', (e) => console.log(e.order));
```

For presence rooms with thousands of members, use a `presence-large-*`
channel and [`@hibira-io/large-presence`](https://github.com/hibira-io/large-presence-js).

### React and Vue starter kits

The Laravel 12+ React and Vue starter kits configure Echo with
`configureEcho()` from `@laravel/echo-react` or `@laravel/echo-vue` and
listen with `useEcho()`. In those apps `hibira:install` writes
`resources/js/hibira-echo.ts` (`.js` in JavaScript apps) and points
`configureEcho()` in `resources/js/app.tsx` (Vue: `app.ts`) at it:

```tsx
import { configureEcho } from '@laravel/echo-react';
import { hibiraEcho } from './hibira-echo';

configureEcho(hibiraEcho);
```

```sh
npm install @laravel/echo-react pusher-js   # or @laravel/echo-vue
```

The hooks then work unchanged:

```tsx
useEcho(`orders.${orderId}`, 'OrderShipped', (e) => console.log(e.order));
useEchoPresence(`rooms.${roomId}`, 'MessageSent', (e) => addMessage(e));
```

`hibiraEcho` uses a pusher-js client that joins
[chunked events](#events-over-4-kb), so `useEcho()` also receives Laravel AI
SDK events over your plan's size limit.

### Livewire

Livewire listens through `window.Echo`, so the `echo.js` above is all it
needs (the Livewire starter kit has no React or Vue, so it gets that file):

```php
use Livewire\Attributes\On;

#[On('echo-private:orders.{order.id},OrderShipped')]
public function refreshOrder(): void
{
    $this->order->refresh();
}
```

## Push notifications

Push uses the Beams server SDK, which is optional since 0.3. Install it
first (`-W` lets Composer use Guzzle 7, which the SDK needs, on Laravel 13):

```bash
composer require pusher/pusher-push-notifications -W
```

Enable push on your app page (Push notifications), upload your APNs key or
FCM service account there, and add:

```ini
HIBIRA_PUSH_INSTANCE_ID=your-instance-id
HIBIRA_PUSH_SECRET_KEY=your-secret-key
```

Send with a notification:

```php
use Hibira\Laravel\Push\HibiraPushMessage;

class OrderShippedNotification extends Notification
{
    public function via($notifiable): array
    {
        return ['hibira-push'];
    }

    public function toHibiraPush($notifiable): HibiraPushMessage
    {
        return HibiraPushMessage::create('Order shipped', "Order #{$this->order->id} is on its way.")
            ->link(route('orders.show', $this->order)) // opened when a browser notification is clicked
            ->data(['order_id' => $this->order->id])
            ->sound();
    }
}

$user->notify(new OrderShippedNotification($order));
```

The notification goes to every device signed in as that user. The user ID is
the model's key, or what `routeNotificationForHibiraPush()` returns if your
model defines it. To send to an interest instead, add
`->interests('news')`.

`HibiraPushMessage` fills APNs, FCM and Web Push from one title and body.
`->only('apns', 'fcm')` limits the platforms, and `->apns([...])`,
`->fcm([...])` and `->web([...])` merge platform-specific fields on top.

Or publish directly with the `HibiraPush` facade (the
pusher-push-notifications client, pointed at Hibira):

```php
use Hibira\Laravel\Facades\HibiraPush;

HibiraPush::publishToInterests(['news'], HibiraPushMessage::create('Hello')->toArray());
```

### Signed-in users

The web, Android and iOS SDKs link a device to a user with `setUserId`,
which fetches a token from your backend. Turn on the token route:

```ini
HIBIRA_PUSH_TOKEN_ROUTE=push/user-token
```

It is behind the `web` and `auth` middleware (change
`hibira.push.token_middleware` for an API guard) and refuses a `user_id`
that is not the signed-in user's. Point the SDKs at it, for example in the
browser with [`@hibira-io/push-web`](https://github.com/hibira-io/hibira-push-web):

```js
await push.setUserId(String(userId), new TokenProvider({ url: '/push/user-token' }));
```

## Webhooks

Turn on the webhook route:

```ini
HIBIRA_WEBHOOK_PATH=hibira/webhook
```

Add `https://your-app.example/hibira/webhook` on your app page (Webhooks).
Each request's signature is checked with your app secret, then every event
is dispatched as `Hibira\Laravel\Events\WebhookReceived`:

```php
use Hibira\Laravel\Events\WebhookReceived;

Event::listen(function (WebhookReceived $webhook) {
    if ($webhook->name === 'member_removed') {
        Room::markOffline($webhook->channel, $webhook->userId());
    }
});
```

Events: `channel_occupied`, `channel_vacated`, `member_added`,
`member_removed`, `client_event`, `cache_miss` and `subscription_count`.
The route skips CSRF because it is outside the `web` middleware group.
After you rotate the app secret, webhooks keep verifying with the old
secret until you deploy the new one.

## Chat

The [Hibira Chat API](https://hibira.io/chat-api?utm_source=github&utm_medium=readme)
stores conversations, members and messages for you, with read receipts,
unread counts and push to offline phones. Your server decides who talks to
whom; browsers and apps read and write as their own user and get new
messages live. No chat tables of your own.

```sh
php artisan hibira:install --chat
```

That sets `HIBIRA_CHAT_ROUTES=true`, which adds two routes for signed-in
users:

| Route | For |
|---|---|
| `GET /hibira/chat/token` | a Chat API user token (the web chat, the iOS, Android, Flutter and React Native UI kits) |
| `POST /hibira/chat/user-auth` | `pusher.signin()`, so `chat.*` events arrive on the user's connection |

Mobile apps that sign in with an API token get the same two under `api/`
when you publish the config and set `'api_middleware' => ['api', 'auth:sanctum']`
under `chat`.

Add the trait to your User model:

```php
use Hibira\Laravel\Chat\HasHibiraChat;

class User extends Authenticatable
{
    use HasHibiraChat; // hibiraChatId() is the auth identifier, hibiraChatName() the name
}
```

Then from your server:

```php
use Hibira\Laravel\Facades\HibiraChat;

// A direct chat between two people: the same pair always gets the same conversation.
$conversation = $teacher->startHibiraChat([$parent]);
$teacher->sendHibiraChatMessage($conversation['conversation']['id'], 'See you at the parents evening.');

// A group kept in step with your database: creates it, adds and removes members.
HibiraChat::syncMembers('class-'.$class->id, $class->students->pluck('id')->push($class->teacher_id), [
    'name' => $class->name,
]);

// Read history and a user's inbox.
HibiraChat::messages('class-12', null, null, 50); // the newest 50
$teacher->hibiraConversations();                    // with unread counts and the last message
```

Every other Chat API call is `HibiraChat::request('POST', '/conversations/c1/typing', [], [...])`.
Errors throw `Hibira\Laravel\Chat\ChatException` with the HTTP status as
the code.

### Notifications into a conversation

The `hibira-chat` notification channel posts a notification into a
conversation, from a member or as a system message:

```php
use Hibira\Laravel\Chat\HibiraChatMessage;

class SchoolClosed extends Notification
{
    public function via($notifiable) { return ['hibira-chat']; }

    public function toHibiraChat($notifiable)
    {
        return HibiraChatMessage::create('School closes at noon on Friday.')
            ->push('always', 'School notice'); // ->from($principal) to send as a member
    }
}

// The class model says which conversation it is
public function routeNotificationForHibiraChat() { return 'class-'.$this->id; }
```

### In the browser and in apps

```js
import Pusher from 'pusher-js';

const pusher = new Pusher(import.meta.env.VITE_HIBIRA_APP_KEY, {
  cluster: 'hkg',
  wsHost: import.meta.env.VITE_HIBIRA_HOST,
  forceTLS: true,
  userAuthentication: { endpoint: '/hibira/chat/user-auth', headers: { 'X-CSRF-TOKEN': csrf } },
});
pusher.signin();
pusher.user.bind('chat.message', ({ message }) => show(message));

// The user token lets the page read and send without routes of your own
const { token } = await (await fetch('/hibira/chat/token')).json();
```

The [Chat UI kits](https://hibira.io/guides/chat-ui-kits?utm_source=github&utm_medium=readme)
give iOS, Android, Flutter and React Native apps ready-made conversation
screens with the same two routes.

## Chat in your own database (customer-managed)

Prefer to keep every conversation in your own database? The `local` chat
driver stores conversations, members, messages, read receipts, reactions
and attachments in your app's database through Eloquent, with your own
users and your own auth. Hibira only carries the realtime hints
(`{"seq": 7, "from": "42", "rev": 12}`), never message text, and you don't
need a Chat API plan. Needs PHP 8.1+ and Laravel 10+ (Preview).

```sh
php artisan hibira:chat:install --driver=local   # sets HIBIRA_CHAT_DRIVER=local, publishes one migration
php artisan migrate                              # adds chat_* tables; never drops or changes yours
```

Then schedule the outbox so hints that Hibira didn't get are retried:

```php
// routes/console.php
Schedule::command('hibira:chat:outbox')->everyMinute();
```

Your signed-in users now have a chat API at `/api/chat` (the routes in
[chat-ui spec/openapi.yaml](https://github.com/hibira-io/chat-ui/blob/main/spec/openapi.yaml)):

| Route | |
|---|---|
| `GET /api/chat/me` | The user and their channel `private-chat-user.{id}` |
| `GET/POST /api/chat/conversations` | List (with unread counts) / start a direct or group conversation |
| `GET /api/chat/conversations/{id}/messages?after=&since_rev=` | New messages plus edits, deletes and reactions since `rev` |
| `GET …/messages?before=` | Older messages |
| `POST …/messages` | Send (`client_id` makes retries safe) |
| `PATCH/DELETE …/messages/{seq}` | Edit / delete |
| `POST/DELETE …/messages/{seq}/reactions` | React |
| `POST …/read`, `POST …/typing`, `GET …/search?q=` | Read receipts, typing, search |
| `POST …/members`, `DELETE …/members/{user}` | Group members (removal ends access at once) |
| `POST …/attachments`, `GET /api/chat/attachments/{id}` | Files on your own disk, members only |

Channel auth for `private-chat.{id}` (members only) and
`private-chat-user.{id}` (that user) is registered for you on
`/broadcasting/auth`.

In the browser, [`@hibira-io/chat-ui`](https://github.com/hibira-io/chat-ui)
reads and writes those routes:

```js
import { createChatClient, createConversation } from '@hibira-io/chat-ui';

const chat = createChatClient({
  baseUrl: '/api/chat',
  headers: () => ({ 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }),
});
const { channel, load, send } = chat.forConversation(conversationId);
createConversation({ pusher: window.Echo.connector.pusher, channel, me: String(userId), load, send }).start();
```

How it works:

- **Your database is the source of truth.** Each change runs in one
  transaction: the conversation row's `last_seq`/`rev` go up (an `UPDATE`
  that locks the row, so concurrent sends never share a seq), the message is
  stored, and its hint goes into `chat_outbox`. A rolled-back change
  publishes nothing.
- **Hibira outages never lose messages.** Hints are published after the
  response (`HIBIRA_CHAT_DELIVERY=terminate`, default), from a queue job
  (`queue`) or only by `php artisan hibira:chat:outbox --loop` (`worker`).
  Failures retry with exponential backoff (1 s → 5 min) and are
  dead-lettered after 12 attempts; `hibira:chat:outbox --retry-dead`
  requeues them. Rows are claimed with a lease, so several workers can run.
- **Pages always catch up.** Delivery is at least once and pages compare
  `seq`/`rev`, so repeats and out-of-order hints are harmless, and a page
  that was offline loads everything it missed, including edits and deletes.
- **Access:** non-members get 404 on every route; only the sender edits;
  the sender or a group owner/admin deletes; a removed member is refused by
  the API and by channel auth immediately. Add your own rules with
  `Gate::define('hibira-chat', fn ($user, string $action, $conversation) => …)`.
- **Users:** any key type (int, UUID, ULID, string); chat IDs are strings.
  Implement `Hibira\Laravel\Chat\Local\IdentityResolver` to map users your
  own way, and `TenantResolver` to scope every query by tenant.
- Attachments go to your filesystem disk (`HIBIRA_CHAT_DISK`) and download
  only through the chat route, for members.
- Health: `php artisan hibira:chat:status` (tables, outbox backlog, dead hints).
- **SQLite:** fine for development. With several PHP workers sending at
  once, set `'busy_timeout' => 10000`, `'journal_mode' => 'wal'` and
  `'transaction_mode' => 'IMMEDIATE'` on the `sqlite` connection in
  `config/database.php`, or concurrent sends fail with "database is locked".
  MySQL 8+, MariaDB and PostgreSQL need nothing extra.

Settings live under `hibira.chat.local` (`php artisan vendor:publish
--tag=hibira-config`): route prefix and middleware (for example
`['api', 'auth:sanctum']` for mobile apps), database connection, table
prefix, limits, attachment disk and types, delivery mode.

| Feature | Managed (`HIBIRA_CHAT_DRIVER=managed`) | Local (`local`) |
|---|---|---|
| Storage | Hibira | Your database |
| Direct + group conversations, members, roles | Yes | Yes |
| Send, history, sync, edit, delete | Yes | Yes |
| Read receipts, unread counts, typing | Yes | Yes |
| Reactions, replies, mentions, attachments, search | Yes | Yes (search: SQL `LIKE`) |
| Missed-edit recovery | Live events | `rev` + `changes` |
| Push to offline phones | Yes | Not yet |
| Pins, forwarding, translation, calls | Yes | Not yet |
| Needs a Chat API plan | Yes | No (Realtime only) |

## Waiting rooms

Put a ticket drop or a launch page behind a Hibira waiting room: visitors
take a queue number on a hosted waiting page, watch the line move, and come
back with a signed pass when their number is up.

Create a room (its return address defaults to `APP_URL`):

```sh
php artisan hibira:waiting-room presale create --rate=300 --title="Winter presale"
```

Protect routes with the `hibira.waiting` middleware:

```php
Route::middleware('hibira.waiting:presale')->group(function () {
    Route::get('/drop', [DropController::class, 'show']);
    Route::post('/drop/checkout', [DropController::class, 'checkout']);
});
```

A visitor without a pass is redirected to the waiting page (in the app's
locale). The pass they bring back is checked locally with the app secret,
no API call, kept in an HTTP-only cookie until it expires, and taken off
the address. A `POST` without a pass gets a `403` JSON answer. The pass is
on the request:

```php
$pass = $request->attributes->get('hibira_pass'); // Hibira\Laravel\WaitingRooms\Pass
$pass->number;   // queue number
$pass->ticketId; // record it at checkout to allow one checkout per number
```

To keep the site open if the waiting page can't be reached, set
`HIBIRA_WAITING_ROOM_FAIL_OPEN=true`. Before redirecting a visitor without a
pass, the middleware checks the room's status (1.5 seconds,
`HIBIRA_WAITING_ROOM_FAIL_OPEN_TIMEOUT`, one check per room every 15
seconds). A timeout, network error or 5xx lets the visitor through, with
`$request->attributes->get('hibira_fail_open') === true` and no pass.

Run the room from code or the command line:

```php
use Hibira\Laravel\Facades\Hibira;

Hibira::waitingRoom('presale')->pause();          // keep the line, admit nobody
Hibira::waitingRoom('presale')->open();
Hibira::waitingRoom('presale')->admit(500);       // let 500 more in now
Hibira::waitingRoom('presale')->rate(600);        // per minute
Hibira::waitingRoom('presale')->notice('Restock at 3pm');
Hibira::waitingRoom('presale')->close();          // sold out
Hibira::waitingRoom('presale')->get();            // live counters
Hibira::waitingRoom('presale')->url(route('drop'));
```

`Hibira\Laravel\Facades\WaitingRoom` does the same (`WaitingRoom::room('presale')`,
`WaitingRoom::all()`, `WaitingRoom::verifyPass($pass, 'presale')`). Failed
calls throw `Hibira\Laravel\WaitingRooms\WaitingRoomException` with the
server's message and `->status`.

```sh
php artisan hibira:waiting-room                       # list rooms
php artisan hibira:waiting-room presale               # status
php artisan hibira:waiting-room presale pause         # open, close too
php artisan hibira:waiting-room presale admit --count=500
php artisan hibira:waiting-room presale notice --message="Restock at 3pm"
```

`HIBIRA_WAITING_ROOMS=false` lets every request through, for local
development. During a secret rotation, put the old secret in
`HIBIRA_PREVIOUS_APP_SECRET` so passes signed with it keep working until
they expire. For a Filament panel, `hibira-io/filament` adds a Waiting
rooms page.

## Laravel AI SDK agents

With the [Laravel AI SDK](https://github.com/laravel/ai) (`laravel/ai`, Laravel 12+ and PHP 8.3+),
queue an agent and stream its events to the signed-in user's private
channel:

```php
use App\Ai\Agents\SupportAgent;
use Hibira\Laravel\Ai\AgentChannel;

Route::post('/chat', function (Request $request) {
    (new SupportAgent)
        ->forUser($request->user())
        ->broadcastOnQueue($request->string('message'), AgentChannel::user($request->user()));

    return response()->noContent();
})->middleware('auth');
```

`AgentChannel::user($user)` is `private-hibira-ai.user.{id}`, and
`AgentChannel::conversation($conversationId)` is
`private-hibira-ai.conversation.{id}`. The package authorizes both: a user
may join only their own channel, and a conversation's channel only when
the conversation was stored for them. You don't add them to
`routes/channels.php` (set `HIBIRA_AI_CHANNELS=false` to authorize them
yourself). Keep a queue worker running.

To finish a turn that paused for tool approvals, broadcast the rest on the
same channel:

```php
(new SupportAgent)
    ->continue($conversationId, as: $user)
    ->broadcastOnQueue(Decisions::from($request->input('decisions')), AgentChannel::user($user));
```

In the browser, [`@hibira-io/react`](https://github.com/hibira-io/react)
and [`@hibira-io/vue`](https://github.com/hibira-io/vue) (0.2 and later)
put the stream back together, on the Echo connection you already have:

```jsx
import { HibiraProvider, useAgentStream } from '@hibira-io/react';

<HibiraProvider client={window.Echo.connector.pusher}>
    <Chat />
</HibiraProvider>

function Chat() {
    const { text, status, toolCalls, approvals, error } = useAgentStream(`private-hibira-ai.user.${user.id}`, { rewind: true });
    // status: idle, streaming, awaiting_approval, done or error
}
```

`rewind: true` replays what the page missed after a reload or a dropped
connection when channel history is on for the app (Hobby plans and up).

### Events over 4 KB

The Free plan accepts events of up to 4 KB (10 KB on Hobby and Starter),
and a tool result is often bigger: the Channels API refuses it and the
browser never sees it. The `hibira` connection splits any Laravel AI
stream event over `HIBIRA_MAX_EVENT_BYTES` into `hibira:chunk` events
that `useAgentStream()`, and the `echo.js` stub for Echo listeners, join
back together. You don't need `#[WithoutBroadcasting(ToolResult::class)]`
to stay under the limit.

```ini
HIBIRA_MAX_EVENT_BYTES=4096   # your plan's per-event limit; higher means fewer chunks
HIBIRA_CHUNK_EVENTS=ai        # ai (default), all (every event), or off
```

Each chunk counts as a message. With `all`, your own big events are split
too, and every listener needs the joiner: re-run `php artisan
hibira:install --force`, or copy the end of
[`stubs/echo.js`](stubs/echo.js) into your `echo.js`.

### Laravel Boost

The package ships [Laravel Boost](https://github.com/laravel/boost)
guidelines and a `hibira-realtime` skill. Run `php artisan boost:install`
(or `boost:update`) and your AI agent knows how to broadcast, stream
agents and check the setup.

## Checking the setup

```sh
php artisan hibira:doctor
```

It checks the credentials (as `hibira:check` does), the broadcast
connection, the `/broadcasting/auth` route, the queue, `VITE_HIBIRA_APP_KEY`,
the Echo file, chunking and, with `laravel/ai`, the agent channels,
agents that skip broadcasting tool results and your `@hibira-io/react` /
`vue` versions. Each problem comes with the fix. `--offline` skips the
API call.

## Configuration

`client_options` needs pusher-php-server 5 or later. Publish
`config/hibira.php` to change more:

```sh
php artisan vendor:publish --tag=hibira-config
```

| Setting | `.env` | Default |
|---|---|---|
| `host` | `HIBIRA_HOST` | `ws.hibira.io`; use the host your app page shows, such as `ws-edge.hibira.io` for apps on Pro and up that use edge delivery, or `ws-<cluster>.hibira.io` for apps in another region |
| `port`, `scheme` | `HIBIRA_PORT`, `HIBIRA_SCHEME` | `443`, `https` |
| `options`, `client_options` | | Extra pusher-php-server and Guzzle options |
| `push.endpoint` | `HIBIRA_PUSH_ENDPOINT` | `https://ws.hibira.io` |
| `push.token_route` | `HIBIRA_PUSH_TOKEN_ROUTE` | off |
| `webhooks.path` | `HIBIRA_WEBHOOK_PATH` | off |
| `chunking.max_bytes` | `HIBIRA_MAX_EVENT_BYTES` | `4096`, the Free plan's per-event limit |
| `chunking.events` | `HIBIRA_CHUNK_EVENTS` | `ai`; or `all`, `off` |
| `ai.channels` | `HIBIRA_AI_CHANNELS` | `true`: authorize the `AgentChannel` channels |
| `chat.routes` | `HIBIRA_CHAT_ROUTES` | `false`; `true` adds the chat token and sign-in routes |
| `chat.token_ttl` | `HIBIRA_CHAT_TOKEN_TTL` | `3600` seconds |
| `waiting_rooms.enabled` | `HIBIRA_WAITING_ROOMS` | `true`; `false` lets every request past `hibira.waiting` |
| `waiting_rooms.previous_secret` | `HIBIRA_PREVIOUS_APP_SECRET` | none |
| `waiting_rooms.page_host` | `HIBIRA_WAITING_ROOM_HOST` | the `host` above |

The `hibira` broadcast connection needs no entry in
`config/broadcasting.php`. To broadcast to a second Hibira app, add a
connection with its own credentials; any key you leave out comes from
`config/hibira.php`:

```php
'connections' => [
    'hibira-tokyo' => [
        'driver' => 'hibira',
        'app_id' => env('HIBIRA_TOKYO_APP_ID'),
        'key' => env('HIBIRA_TOKYO_APP_KEY'),
        'secret' => env('HIBIRA_TOKYO_APP_SECRET'),
        'host' => 'ws-tyo.hibira.io',
    ],
],
```

## Coming from Reverb

Hibira speaks the same protocol as Reverb, so your events, channel names
and `routes/channels.php` stay as they are. One command switches the app:

```sh
php artisan hibira:install --from-reverb
```

It sets `BROADCAST_CONNECTION=hibira`, adds the `HIBIRA_*` settings,
comments out the `REVERB_*` and `VITE_REVERB_*` lines in `.env` and
`.env.example` (the values stay, so you can switch back), and replaces the
Reverb Echo client: `configureEcho({ broadcaster: 'reverb' })` in the
starter kits, or a Reverb `resources/js/echo.js`. Then:

1. Fill in the `HIBIRA_*` values from [hibira.io/portal](https://hibira.io/portal) and rebuild your assets.
2. Stop the `php artisan reverb:start` process: the Forge daemon, Supervisor program or container that ran it.
3. When nothing else uses it, `composer remove laravel/reverb` and delete `config/reverb.php`.

`hibira:install` without the flag never touches a Reverb client; it tells
you to rerun with `--from-reverb`, and `hibira:doctor` flags any Echo
client still on `broadcaster: 'reverb'`.

## Deploying

Hibira runs the WebSocket servers, so a deploy has nothing extra to run
except the queue worker that sends `ShouldBroadcast` events (or use
`ShouldBroadcastNow`). Set the `HIBIRA_*` and `VITE_HIBIRA_*` variables
before `npm run build`, because Vite bakes the `VITE_*` values into the
bundle.

- **Laravel Forge:** add the variables under Environment and keep the
  queue worker. No WebSocket daemon, port or Nginx proxy for `/app`.
- **Laravel Vapor:** works as is. Vapor has no long-running process for
  `reverb:start`, and broadcasting to Hibira is a plain HTTPS call. Add the
  variables to the environment, and the `VITE_HIBIRA_*` ones to the build
  step too.
- **Laravel Cloud:** add the variables to the environment; you don't need
  a WebSocket resource.
- **Octane, FrankenPHP and RoadRunner:** nothing changes. Each broadcast is
  one HTTPS request from your app.
- **Docker and Kubernetes:** no extra container or sticky sessions for
  WebSockets.

## Coming from the pusher broadcaster

Your events, channel names and `routes/channels.php` stay the same. Run
`hibira:install`, fill in the `HIBIRA_*` values and switch your Echo
options to the `VITE_HIBIRA_*` ones (or let `hibira:install --force`
replace `echo.js`). You can remove the `PUSHER_*` settings afterwards.

Without the package, the built-in `pusher` connection works too, as long as
`config/broadcasting.php` passes `host`, `port`, `scheme` and `useTLS` in its
options (configs from older Laravel versions often pass only the cluster,
which sends traffic to pusher.com):

```ini
PUSHER_HOST=ws.hibira.io
PUSHER_PORT=443
PUSHER_SCHEME=https
```

## Examples

A full Laravel chat app using this package is in
[hibira-io/examples](https://github.com/hibira-io/examples/tree/main/laravel-chat).

## Development

```sh
composer install
composer test
```

## License

[MIT](LICENSE)

## 中文摘要

`hibira-io/laravel` 让 Laravel 应用一行 `composer require` 接上
[Hibira](https://hibira.io)：broadcast 驱动、Laravel Echo 客户端、iOS / Android /
浏览器推送、带签名验证的 webhook、等候室 middleware，以及 Laravel AI SDK
的流式输出（自动切分超过 4 KB 的事件）。支持 Laravel 5.6 到 13。

- `php artisan hibira:install` 写入 `.env` 设置和 Echo 客户端；React / Vue
  starter kit 会改用 `configureEcho(hibiraEcho)`，`useEcho()` 不用改。
- 从 Reverb 迁移：`php artisan hibira:install --from-reverb`，事件、频道和
  `routes/channels.php` 都不用改，之后停掉 `reverb:start` 即可。
- 部署到 Forge、Vapor、Laravel Cloud 或 Octane / FrankenPHP 都不需要额外跑
  WebSocket 服务，只要保留 queue worker。
- 等候室 middleware 设 `HIBIRA_WAITING_ROOM_FAIL_OPEN=true` 后，等候页连不上时
  （1.5 秒超时、网络错误或 5xx）会直接放行访客，不会让页面打不开。
- `php artisan hibira:doctor` 检查整套设置，并给出修正方法。
- `php artisan hibira:check` 会以 `APP_URL` 的来源实际连一次 WebSocket，检查
  Allowed origins。`localhost` 和 `127.0.0.1` 在浏览器看来是不同网站，两个都
  会检查。
- Chat：`php artisan hibira:install --chat` 会加上 `GET /hibira/chat/token`
  （Chat API user token）和 `POST /hibira/chat/user-auth`（`pusher.signin()`）
  两条路由。User model 加上 `HasHibiraChat` 后可用 `startHibiraChat()` 开一对一
  对话，`HibiraChat::syncMembers()` 让班级或群组成员与数据库同步，
  `hibira-chat` 通知频道可以把 Laravel 通知发进对话。

- 客户自管聊天（`HIBIRA_CHAT_DRIVER=local`）：`php artisan hibira:chat:install --driver=local` 后 `php artisan migrate`，对话、成员、消息、已读、表情和附件都存在你自己的数据库（Eloquent），用你自己的用户和登录；Hibira 只传 seq/rev 提示，不传消息内容。变更与提示在同一个事务写入 outbox，Hibira 断线也不会丢消息，离线时错过的编辑和删除会自动补齐。
