<?php

namespace Hibira\Laravel\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Hibira\Laravel\Chat\Chat;
use Hibira\Laravel\Chat\ChatException;
use Hibira\Laravel\Chat\HasHibiraChat;
use Hibira\Laravel\Chat\HibiraChatMessage;
use Hibira\Laravel\Facades\Hibira;
use Hibira\Laravel\Facades\HibiraChat;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;

class ChatTest extends TestCase
{
    /** @var array */
    protected $history = [];

    /** @var array */
    protected $responses = [];

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('hibira.chat.routes', true);
        $app['config']->set('hibira.chat.middleware', []);
        $app['config']->set('hibira.chat.api_middleware', ['api']);
    }

    /** Answers Chat API calls with $responses ([status, body]) and records [method, path, query, body]. */
    protected function fakeHibira(array $responses): Chat
    {
        $this->history = [];
        $this->responses = $responses;
        $handler = function ($request) {
            $query = [];
            parse_str($request->getUri()->getQuery(), $query);
            $this->history[] = [$request->getMethod(), $request->getUri()->getPath(), $query, (string) $request->getBody()];
            [$status, $body] = array_shift($this->responses);

            return new \GuzzleHttp\Promise\FulfilledPromise(new Response($status, [], $body));
        };
        $chat = new Chat($this->app['config']['hibira'], new Client(['handler' => HandlerStack::create($handler)]));
        $this->app->instance(Chat::class, $chat);
        $this->app->instance('hibira.chat', $chat);
        HibiraChat::clearResolvedInstance('hibira.chat');

        return $chat;
    }

    public function test_signs_requests_like_the_http_api()
    {
        $chat = $this->fakeHibira([[201, '{"message":{"seq":1,"text":"Hello"}}']]);

        $result = $chat->sendMessage('class 6a', '42', 'Hello', ['name' => 'Priya']);

        $this->assertSame(1, $result['message']['seq']);
        [$method, $path, $query, $body] = $this->history[0];
        $this->assertSame('POST', $method);
        $this->assertSame('/apps/1001/chat/conversations/class%206a/messages', $path);
        $this->assertSame(['user_id' => '42', 'text' => 'Hello', 'name' => 'Priya'], json_decode($body, true));
        $this->assertSame(md5($body), $query['body_md5']);

        $signed = $query;
        unset($signed['auth_signature']);
        ksort($signed);
        $pairs = [];
        foreach ($signed as $k => $v) {
            $pairs[] = "$k=$v";
        }
        // Signed over the decoded path, as the server checks it.
        $expected = hash_hmac('sha256', "POST\n/apps/1001/chat/conversations/class 6a/messages\n".implode('&', $pairs), 'sk_test');
        $this->assertSame($expected, $query['auth_signature']);
    }

    public function test_errors_throw_with_the_status()
    {
        $chat = $this->fakeHibira([[403, '{"error":"not a member"}'], [404, '{"error":"not found"}']]);

        try {
            $chat->sendMessage('c1', 'u1', 'hi');
            $this->fail('expected an exception');
        } catch (ChatException $e) {
            $this->assertSame(403, $e->getCode());
            $this->assertSame('not a member', $e->getMessage());
        }

        $this->assertNull($chat->getConversation('missing'));
    }

    public function test_deleting_a_missing_conversation_is_fine()
    {
        $chat = $this->fakeHibira([[404, '{"error":"conversation not found"}'], [500, '{"error":"boom"}']]);

        $this->assertSame([], $chat->deleteConversation('gone'));
        $this->expectException(ChatException::class);
        $chat->deleteConversation('c1');
    }

    public function test_sync_members_adds_and_removes()
    {
        $chat = $this->fakeHibira([
            [200, '{"conversation":{"id":"class-6a","members":[{"user_id":"1"},{"user_id":"2"}]}}'],
            [200, '{"conversation":{}}'],
            [200, '{"conversation":{}}'],
        ]);

        $diff = $chat->syncMembers('class-6a', [1, 3]);

        $this->assertSame(['added' => ['3'], 'removed' => ['2']], $diff);
        $this->assertSame('POST', $this->history[1][0]);
        $this->assertSame(['user_ids' => ['3']], json_decode($this->history[1][3], true));
        $this->assertSame(['DELETE', '/apps/1001/chat/conversations/class-6a/members/2'], [$this->history[2][0], $this->history[2][1]]);
    }

    public function test_sync_members_creates_a_missing_conversation()
    {
        $chat = $this->fakeHibira([[404, '{"error":"not found"}'], [201, '{"conversation":{"id":"class-6a"}}']]);

        $chat->syncMembers('class-6a', ['1', '2'], ['name' => 'Grade 6 A']);

        $this->assertSame('PUT', $this->history[1][0]);
        $this->assertSame(['members' => ['1', '2'], 'name' => 'Grade 6 A'], json_decode($this->history[1][3], true));
    }

    public function test_user_token_is_an_hs256_jwt()
    {
        $token = app(Chat::class)->userToken('42', 600, 'class-6a');

        [$header, $payload, $signature] = explode('.', $token['token']);
        $this->assertSame(['alg' => 'HS256', 'typ' => 'JWT'], json_decode(base64_decode(strtr($header, '-_', '+/')), true));
        $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
        $this->assertSame('42', $claims['sub']);
        $this->assertSame('class-6a', $claims['conv']);
        $this->assertEqualsWithDelta(time() + 600, $claims['exp'], 2);
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', "$header.$payload", 'sk_test', true)), '+/', '-_'), '=');
        $this->assertSame($expected, $signature);
    }

    public function test_client_url_points_at_the_me_routes()
    {
        $this->assertStringEndsWith('/apps/'.config('hibira.app_id').'/chat/me', app(Chat::class)->clientUrl());
        $this->assertStringStartsWith(app(Chat::class)->baseUrl(), app(Chat::class)->clientUrl());
    }

    public function test_sign_in_signs_the_user_data()
    {
        $auth = app(Chat::class)->signIn('123.456', '42', ['name' => 'Priya']);

        $this->assertSame('{"id":"42","user_info":{"name":"Priya"}}', $auth['user_data']);
        $this->assertSame('pk_test:'.hash_hmac('sha256', '123.456::user::'.$auth['user_data'], 'sk_test'), $auth['auth']);
    }

    public function test_routes_serve_a_token_and_sign_in_for_the_signed_in_user()
    {
        $user = new ChatTestUser(['id' => 7, 'name' => 'Priya Raman']);

        $this->actingAs($user)->getJson('/hibira/chat/token')
            ->assertStatus(200)
            ->assertJson(['user_id' => '7']);

        $response = $this->actingAs($user)->postJson('/hibira/chat/user-auth', ['socket_id' => '1.2'])->assertStatus(200);
        $this->assertSame('{"id":"7","user_info":{"name":"Priya Raman"}}', $response->json('user_data'));

        $this->actingAs($user)->postJson('/hibira/chat/user-auth', ['socket_id' => 'bad'])->assertStatus(422);
        $this->actingAs($user)->getJson('/api/hibira/chat/token')->assertStatus(200);
    }

    public function test_routes_need_a_signed_in_user()
    {
        $this->getJson('/hibira/chat/token')->assertStatus(401);
    }

    public function test_start_chat_reuses_the_same_direct_conversation()
    {
        $this->fakeHibira([
            [404, '{"error":"not found"}'],
            [201, '{"conversation":{"id":"x"}}'],
        ]);
        $priya = new ChatTestUser(['id' => 7, 'name' => 'Priya']);
        $arjun = new ChatTestUser(['id' => 170, 'name' => 'Arjun']);

        $priya->startHibiraChat([$arjun]);
        $id = basename($this->history[0][1]);
        $this->assertSame(['members' => ['170', '7']], json_decode($this->history[1][3], true));

        $this->fakeHibira([[200, '{"conversation":{"id":"x"}}']]);
        $arjun->startHibiraChat([$priya]);
        $this->assertSame($id, basename($this->history[0][1]));
        $this->assertCount(1, $this->history);
    }

    public function test_the_notification_channel_posts_into_the_conversation()
    {
        $this->fakeHibira([[201, '{"message":{}}'], [201, '{"message":{}}']]);
        $room = new ChatTestRoom();

        $room->notify(new ChatTestNotice(null));
        $this->assertSame('/apps/1001/chat/conversations/class-6a/system', $this->history[0][1]);
        $this->assertSame(['text' => 'School closes at noon on Friday.', 'push' => 'always'], json_decode($this->history[0][3], true));

        $room->notify(new ChatTestNotice(new ChatTestUser(['id' => 7, 'name' => 'Priya'])));
        $this->assertSame('/apps/1001/chat/conversations/class-6a/messages', $this->history[1][1]);
        $this->assertSame(['user_id' => '7', 'text' => 'School closes at noon on Friday.', 'push' => 'always', 'name' => 'Priya'], json_decode($this->history[1][3], true));
    }

    public function test_the_hibira_facade_reaches_chat()
    {
        $this->assertInstanceOf(Chat::class, Hibira::chat());
    }
}

class ChatTestUser extends GenericUser implements Authenticatable
{
    use HasHibiraChat;

    public function getAttribute($key)
    {
        return $this->attributes[$key] ?? null;
    }
}

class ChatTestRoom
{
    use Notifiable;

    public function routeNotificationForHibiraChat()
    {
        return 'class-6a';
    }

    public function getKey()
    {
        return 1;
    }
}

class ChatTestNotice extends Notification
{
    /** @var ChatTestUser|null */
    public $from;

    public function __construct($from)
    {
        $this->from = $from;
    }

    public function via($notifiable)
    {
        return ['hibira-chat'];
    }

    public function toHibiraChat($notifiable)
    {
        $message = HibiraChatMessage::create('School closes at noon on Friday.')->push('always');

        return $this->from ? $message->from($this->from) : $message;
    }
}
