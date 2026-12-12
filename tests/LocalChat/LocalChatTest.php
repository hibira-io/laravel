<?php

namespace Hibira\Laravel\Tests\LocalChat;

use Hibira\Laravel\Chat\Local\LocalChat;
use Hibira\Laravel\Chat\Local\Models\Conversation;
use Hibira\Laravel\Chat\Local\Models\Message;
use Hibira\Laravel\Chat\Local\Models\OutboxEvent;
use Hibira\Laravel\Chat\Local\Outbox;
use Hibira\Laravel\Chat\Local\TenantResolver;
use Hibira\Laravel\HibiraServiceProvider;
use Hibira\Laravel\Tests\Fixtures\ChatUser;
use Hibira\Laravel\Tests\Fixtures\FakeRealtime;
use Hibira\Laravel\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * The customer-managed chat driver end to end over HTTP, on SQLite. The
 * same behaviour is checked against MySQL and PostgreSQL by the
 * cross-framework conformance suite in CI.
 */
class LocalChatTest extends TestCase
{
    /** @var FakeRealtime */
    protected $realtime;

    protected $a;

    protected $b;

    protected $c;

    protected function setUp(): void
    {
        if (! HibiraServiceProvider::localChatSupported()) {
            $this->markTestSkipped('The local chat driver needs PHP 8.1 and Laravel 10.');
        }
        parent::setUp();
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->nullable();
            $t->string('password')->nullable();
        });
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        $this->a = ChatUser::query()->create(['name' => 'Ana']);
        $this->b = ChatUser::query()->create(['name' => 'Ben']);
        $this->c = ChatUser::query()->create(['name' => 'Cleo']);
        $this->realtime = new FakeRealtime;
        $this->app->instance('hibira', $this->realtime);
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
        $app['config']->set('auth.providers.users.model', ChatUser::class);
        $app['config']->set('hibira.chat.driver', 'local');
        $app['config']->set('hibira.chat.local.middleware', ['auth']);
        $app['config']->set('hibira.chat.local.outbox.delivery', 'worker');
    }

    protected function api(?Authenticatable $as, string $method, string $path, array $data = [])
    {
        if ($as) {
            $this->actingAs($as);
        } else {
            $this->app['auth']->forgetGuards();
        }

        return $this->json($method, '/api/chat'.$path, $data);
    }

    protected function direct(): string
    {
        return $this->api($this->a, 'POST', '/conversations', ['type' => 'direct', 'members' => [(string) $this->b->id]])->json('conversation.id');
    }

    public function test_me_and_unauthenticated_error_shape()
    {
        $this->api(null, 'GET', '/conversations')->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');
        $this->api($this->a, 'GET', '/me')->assertOk()
            ->assertJsonPath('user.id', (string) $this->a->id)
            ->assertJsonPath('user.name', 'Ana')
            ->assertJsonPath('user_channel', 'private-chat-user.'.$this->a->id);
    }

    public function test_direct_conversations_are_made_once_per_pair()
    {
        $first = $this->api($this->a, 'POST', '/conversations', ['type' => 'direct', 'members' => [(string) $this->b->id]])->assertStatus(201);
        $again = $this->api($this->b, 'POST', '/conversations', ['type' => 'direct', 'members' => [(string) $this->a->id]])->assertOk();
        $this->assertSame($first->json('conversation.id'), $again->json('conversation.id'));
        $this->assertSame('private-chat.'.$first->json('conversation.id'), $first->json('conversation.channel'));
        $this->assertCount(2, $first->json('conversation.members'));
        $this->api($this->a, 'POST', '/conversations', ['type' => 'direct', 'members' => ['999']])->assertStatus(422)->assertJsonPath('error.code', 'invalid');
    }

    public function test_outsiders_get_404_everywhere()
    {
        $id = $this->direct();
        $this->api($this->a, 'POST', "/conversations/$id/messages", ['text' => 'secret'])->assertStatus(201);
        foreach ([
            ['GET', "/conversations/$id"], ['GET', "/conversations/$id/messages"], ['POST', "/conversations/$id/messages", ['text' => 'x']],
            ['PATCH', "/conversations/$id/messages/1", ['text' => 'x']], ['DELETE', "/conversations/$id/messages/1"],
            ['POST', "/conversations/$id/read", ['seq' => 1]], ['GET', "/conversations/$id/search?q=secret"],
        ] as $call) {
            $this->api($this->c, $call[0], $call[1], $call[2] ?? [])->assertStatus(404)->assertJsonPath('error.code', 'not_found');
        }
        $this->assertSame([], $this->api($this->c, 'GET', '/conversations')->json('conversations'));
    }

    public function test_send_is_idempotent_and_writes_a_hint_without_text()
    {
        $id = $this->direct();
        $one = $this->api($this->a, 'POST', "/conversations/$id/messages", ['text' => 'Hello **Ben**', 'client_id' => 'k1'])->assertStatus(201);
        $two = $this->api($this->a, 'POST', "/conversations/$id/messages", ['text' => 'Hello **Ben**', 'client_id' => 'k1'])->assertOk();
        $this->assertSame($one->json('message.id'), $two->json('message.id'));
        $this->assertSame(1, Message::query()->count());
        $this->assertSame(1, $one->json('message.seq'));
        $this->assertSame('Ana', $one->json('message.name'));

        $hint = OutboxEvent::query()->where('event', 'message')->firstOrFail();
        $this->assertSame(['private-chat.'.$id], $hint->channels);
        $this->assertSame(['seq' => 1, 'from' => (string) $this->a->id, 'rev' => $one->json('message.rev')], $hint->payload);
        $this->assertStringNotContainsString('Hello', json_encode(OutboxEvent::query()->get()->toArray()));

        $this->app->make(Outbox::class)->publishDue();
        $events = array_column($this->realtime->sent, 'event');
        $this->assertContains('message', $events);
        $this->assertContains('conversation', $events);
        foreach ($this->realtime->sent as $sent) {
            $this->assertStringNotContainsString('Hello', json_encode($sent['data']));
        }
        $this->assertSame(0, OutboxEvent::query()->whereNull('published_at')->count());
    }

    public function test_seqs_are_gap_free_and_sync_returns_them_in_order()
    {
        $id = $this->direct();
        for ($i = 1; $i <= 12; $i++) {
            $this->api($i % 2 ? $this->a : $this->b, 'POST', "/conversations/$id/messages", ['text' => "m$i"]);
        }
        $all = $this->api($this->b, 'GET', "/conversations/$id/messages?after=0&limit=5")->assertOk();
        $this->assertSame([1, 2, 3, 4, 5], array_column($all->json('messages'), 'seq'));
        $this->assertTrue($all->json('has_more'));
        $this->assertSame(12, $all->json('last_seq'));
        $history = $this->api($this->b, 'GET', "/conversations/$id/messages?before=12&limit=3")->assertOk();
        $this->assertSame([9, 10, 11], array_column($history->json('messages'), 'seq'));
        $this->assertSame(range(1, 12), Message::query()->orderBy('seq')->pluck('seq')->all());
    }

    public function test_a_failed_write_rolls_back_the_message_seq_and_hint()
    {
        $id = $this->direct();
        $hints = OutboxEvent::query()->count();
        $this->api($this->a, 'POST', "/conversations/$id/messages", ['text' => 'with file', 'attachments' => ['01NOTAFILE']])
            ->assertStatus(422)->assertJsonPath('error.code', 'invalid');
        $this->assertSame(0, Message::query()->count());
        $this->assertSame(0, Conversation::query()->find($id)->last_seq);
        $this->assertSame($hints, OutboxEvent::query()->count());
        $this->assertSame(1, $this->api($this->a, 'POST', "/conversations/$id/messages", ['text' => 'next'])->json('message.seq'));
    }

    public function test_missed_edits_deletes_and_reactions_come_back_through_changes()
    {
        $id = $this->direct();
        $this->api($this->a, 'POST', "/conversations/$id/messages", ['text' => 'tpyo']);
        $this->api($this->a, 'POST', "/conversations/$id/messages", ['text' => 'oops']);
        $seen = $this->api($this->b, 'GET', "/conversations/$id/messages?after=0")->json();
        $rev = $seen['rev'];

        $this->api($this->b, 'PATCH', "/conversations/$id/messages/1", ['text' => 'hijack'])->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
        $this->api($this->a, 'PATCH', "/conversations/$id/messages/1", ['text' => 'typo'])->assertOk()->assertJsonPath('message.text', 'typo');
        $this->api($this->b, 'DELETE', "/conversations/$id/messages/2")->assertStatus(403);
        $this->api($this->a, 'DELETE', "/conversations/$id/messages/2")->assertOk()->assertJsonPath('message.text', '');
        $this->api($this->a, 'PATCH', "/conversations/$id/messages/2", ['text' => 'back'])->assertStatus(409)->assertJsonPath('error.code', 'conflict');
        $this->api($this->b, 'POST', "/conversations/$id/messages/1/reactions", ['emoji' => '👍'])->assertOk();
        $this->api($this->b, 'POST', "/conversations/$id/messages/1/reactions", ['emoji' => '👍'])->assertOk()
            ->assertJsonPath('message.reactions.👍', [(string) $this->b->id]);

        $sync = $this->api($this->b, 'GET', "/conversations/$id/messages?after=2&since_rev=$rev")->assertOk();
        $changes = collect($sync->json('changes'))->keyBy('seq');
        $this->assertSame('typo', $changes[1]['text']);
        $this->assertNotNull($changes[1]['edited_at']);
        $this->assertNotNull($changes[2]['deleted_at']);
        $this->assertSame([], $sync->json('messages'));
        $this->assertGreaterThan($rev, $sync->json('rev'));
        $events = OutboxEvent::query()->pluck('event')->all();
        foreach (['message.updated', 'message.deleted', 'reaction'] as $e) {
            $this->assertContains($e, $events);
        }
    }

    public function test_read_receipts_and_unread_counts()
    {
        $id = $this->direct();
        foreach (['one', 'two', 'three'] as $t) {
            $this->api($this->a, 'POST', "/conversations/$id/messages", ['text' => $t]);
        }
        $this->assertSame(3, collect($this->api($this->b, 'GET', '/conversations')->json('conversations'))->firstWhere('id', $id)['unread']);
        $this->assertSame(0, collect($this->api($this->a, 'GET', '/conversations')->json('conversations'))->firstWhere('id', $id)['unread']);
        $this->api($this->b, 'POST', "/conversations/$id/read", ['seq' => 2])->assertOk()->assertJson(['last_read_seq' => 2, 'unread' => 1]);
        $this->api($this->b, 'POST', "/conversations/$id/read", ['seq' => 1])->assertOk()->assertJson(['last_read_seq' => 2]);
        $this->api($this->a, 'DELETE', "/conversations/$id/messages/3");
        $this->assertSame(0, collect($this->api($this->b, 'GET', '/conversations')->json('conversations'))->firstWhere('id', $id)['unread']);
    }

    public function test_removed_members_lose_api_and_channel_access()
    {
        $g = $this->api($this->a, 'POST', '/conversations', ['type' => 'group', 'title' => 'Team', 'members' => [(string) $this->b->id]])->assertStatus(201);
        $id = $g->json('conversation.id');
        $chat = $this->app->make(LocalChat::class);
        $this->assertTrue($chat->canSubscribe($chat->actor($this->b), $id));
        $this->api($this->b, 'DELETE', "/conversations/$id/members/".$this->a->id)->assertStatus(403);
        $this->api($this->a, 'DELETE', "/conversations/$id/members/".$this->b->id)->assertStatus(204);
        $this->api($this->b, 'GET', "/conversations/$id")->assertStatus(404);
        $this->api($this->b, 'GET', "/conversations/$id/messages")->assertStatus(404);
        $this->assertFalse($chat->canSubscribe($chat->actor($this->b), $id));
        $this->assertTrue(OutboxEvent::query()->where('event', 'member.removed')->exists());
        $this->assertTrue(OutboxEvent::query()->where('event', 'conversation.removed')->exists());
    }

    public function test_channel_auth_routes_are_registered_for_members_only()
    {
        $id = $this->direct();
        $this->app->instance('hibira', new \Pusher\Pusher('pk_test', 'sk_test', '1001'));
        $channels = Broadcast::driver()->getChannels()->keys()->all();
        $this->assertContains('chat.{conversation}', $channels);
        $this->assertContains('chat-user.{id}', $channels);
        $cb = Broadcast::driver()->getChannels()['chat.{conversation}'];
        $this->assertTrue($cb($this->a, $id));
        $this->assertFalse($cb($this->c, $id));
        $user = Broadcast::driver()->getChannels()['chat-user.{id}'];
        $this->assertTrue($user($this->a, (string) $this->a->id));
        $this->assertFalse($user($this->a, (string) $this->b->id));
    }

    public function test_realtime_outage_never_loses_messages_and_retries_with_backoff()
    {
        $id = $this->direct();
        $this->realtime->fail = true;
        $this->api($this->a, 'POST', "/conversations/$id/messages", ['text' => 'during outage'])->assertStatus(201);
        $outbox = $this->app->make(Outbox::class);
        $r = $outbox->publishDue();
        $this->assertSame(0, $r['published']);
        $this->assertGreaterThan(0, $r['failed']);
        $row = OutboxEvent::query()->where('event', 'message')->first();
        $this->assertSame(1, $row->attempts);
        $this->assertTrue($row->available_at->isFuture());
        $this->assertStringContainsString('RuntimeException 503', $row->last_error);
        // The message is there for anyone who loads.
        $this->assertSame('during outage', $this->api($this->b, 'GET', "/conversations/$id/messages")->json('messages.0.text'));

        // Back up: due rows go out.
        $this->realtime->fail = false;
        Carbon::setTestNow(Carbon::now()->addMinutes(10));
        $this->assertGreaterThan(0, $outbox->publishDue()['published']);
        $this->assertSame(0, OutboxEvent::query()->whereNull('published_at')->count());
        Carbon::setTestNow();
    }

    public function test_hints_dead_letter_after_max_attempts_and_can_be_requeued()
    {
        config(['hibira.chat.local.outbox.max_attempts' => 2]);
        $this->app->forgetInstance(Outbox::class);
        $this->app->forgetInstance(LocalChat::class);
        $id = $this->direct();
        $this->realtime->fail = true;
        $outbox = $this->app->make(Outbox::class);
        $outbox->publishDue();
        Carbon::setTestNow(Carbon::now()->addHour());
        $this->assertGreaterThan(0, $outbox->publishDue()['dead']);
        $this->assertSame(OutboxEvent::query()->count(), $outbox->stats()['dead']);
        $this->realtime->fail = false;
        $this->assertGreaterThan(0, $outbox->retryDead());
        $this->assertGreaterThan(0, $outbox->publishDue()['published']);
        Carbon::setTestNow();
        $this->assertNotNull($id);
    }

    public function test_a_claimed_row_is_not_sent_twice_until_its_lease_ends()
    {
        $this->direct();
        // A worker claimed every row, then crashed before publishing.
        OutboxEvent::query()->update(['claimed_until' => Carbon::now()->addSeconds(30)]);
        $outbox = $this->app->make(Outbox::class);
        $this->assertSame(0, $outbox->publishDue()['published']);
        $this->assertSame([], $this->realtime->sent);
        Carbon::setTestNow(Carbon::now()->addMinute());
        $this->assertGreaterThan(0, $outbox->publishDue()['published']);
        Carbon::setTestNow();
    }

    public function test_tenants_are_isolated()
    {
        $this->app->instance(TenantResolver::class, new class implements TenantResolver {
            public function tenant(Authenticatable $user): ?string
            {
                return $user->getAuthIdentifier() == 3 ? 'school-b' : 'school-a';
            }
        });
        $this->app->forgetInstance(LocalChat::class);
        $id = $this->direct();
        $this->assertSame('school-a', Conversation::query()->find($id)->tenant_id);
        // Cleo is in another tenant: even as a member row, no access.
        \Hibira\Laravel\Chat\Local\Models\Member::query()->create(['conversation_id' => $id, 'user_id' => (string) $this->c->id, 'role' => 'member']);
        $this->api($this->c, 'GET', "/conversations/$id")->assertStatus(404);
        $this->assertSame([], $this->api($this->c, 'GET', '/conversations')->json('conversations'));
    }

    public function test_validation_and_limits()
    {
        $id = $this->direct();
        $this->api($this->a, 'POST', "/conversations/$id/messages", ['text' => ''])->assertStatus(422)->assertJsonPath('error.details.text.0', 'required');
        $this->api($this->a, 'POST', "/conversations/$id/messages", ['text' => str_repeat('x', 4001)])->assertStatus(422);
        $this->api($this->a, 'POST', "/conversations/$id/messages", ['text' => 'ok', 'reply_to' => 99])->assertStatus(422);
        $this->api($this->a, 'GET', "/conversations/$id/messages?after=abc")->assertStatus(422);
    }

    public function test_attachments_use_the_app_disk_and_only_members_download_them()
    {
        Storage::fake('local');
        config(['hibira.chat.local.attachments.disk' => 'local']);
        $this->app->forgetInstance(LocalChat::class);
        $id = $this->direct();
        $up = $this->actingAs($this->a)->post("/api/chat/conversations/$id/attachments", ['file' => UploadedFile::fake()->create('plan.pdf', 12, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(201);
        $att = $up->json('attachment.id');
        $this->api($this->a, 'POST', "/conversations/$id/messages", ['text' => 'see file', 'attachments' => [$att]])->assertStatus(201)
            ->assertJsonPath('message.attachments.0.name', 'plan.pdf');
        $this->actingAs($this->b)->get("/api/chat/attachments/$att")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($this->c)->getJson("/api/chat/attachments/$att")->assertStatus(404);
        $this->actingAs($this->a)->post("/api/chat/conversations/$id/attachments", ['file' => UploadedFile::fake()->create('x.exe', 1, 'application/x-msdownload')], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_policy_hook_can_deny()
    {
        \Illuminate\Support\Facades\Gate::define('hibira-chat', function ($user, $action) {
            return $action !== 'send';
        });
        $id = $this->direct();
        $this->api($this->a, 'POST', "/conversations/$id/messages", ['text' => 'no'])->assertStatus(403);
    }

    public function test_the_migration_rolls_back_only_its_own_tables()
    {
        $migration = require __DIR__.'/../../database/migrations/2026_12_12_000000_create_hibira_chat_tables.php';
        $migration->down();
        $this->assertFalse(Schema::hasTable('chat_messages'));
        $this->assertTrue(Schema::hasTable('users'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('chat_outbox'));
    }

    public function test_status_and_outbox_commands()
    {
        $this->direct();
        $this->artisan('hibira:chat:status')->assertExitCode(0);
        $this->artisan('hibira:chat:outbox')->assertExitCode(0);
        $this->assertSame(0, OutboxEvent::query()->whereNull('published_at')->count());
    }
}
