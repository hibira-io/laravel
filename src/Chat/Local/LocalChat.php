<?php

namespace Hibira\Laravel\Chat\Local;

use Hibira\Laravel\Chat\Local\Models\Attachment;
use Hibira\Laravel\Chat\Local\Models\Block;
use Hibira\Laravel\Chat\Local\Models\Conversation;
use Hibira\Laravel\Chat\Local\Models\Member;
use Hibira\Laravel\Chat\Local\Models\Mention;
use Hibira\Laravel\Chat\Local\Models\Message;
use Hibira\Laravel\Chat\Local\Models\Reaction;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Customer-managed Hibira Chat (HIBIRA_CHAT_DRIVER=local): conversations,
 * members, messages, reads, reactions and attachments in your own database,
 * through Eloquent. Every change writes its realtime hint to the outbox in
 * the same transaction; Hibira only ever sees seq/rev numbers and user IDs.
 * Behaviour follows hibira-io/chat-ui spec/ (v1.1).
 */
class LocalChat
{
    public const SPEC = '1.1';

    /** @var array */
    protected $config;

    /** @var IdentityResolver */
    protected $identity;

    /** @var TenantResolver|null */
    protected $tenants;

    /** @var Outbox */
    protected $outbox;

    public function __construct(array $config, IdentityResolver $identity, Outbox $outbox, ?TenantResolver $tenants = null)
    {
        $this->config = $config;
        $this->identity = $identity;
        $this->outbox = $outbox;
        $this->tenants = $tenants;
    }

    // ---------------------------------------------------------------- users

    public function actor(Authenticatable $user): Actor
    {
        return new Actor($this->identity->id($user), $this->tenants ? $this->tenants->tenant($user) : null, $user);
    }

    public function identity(): IdentityResolver
    {
        return $this->identity;
    }

    public function channel(string $conversationId): string
    {
        return ($this->config['channel_prefix'] ?? 'private-chat.').$conversationId;
    }

    public function userChannel(string $userId): string
    {
        return ($this->config['user_channel_prefix'] ?? 'private-chat-user.').$userId;
    }

    /** Whether a user may subscribe to a conversation's channel (current member, same tenant). */
    public function canSubscribe(Actor $actor, string $conversationId): bool
    {
        return $this->membership($actor, $conversationId) !== null;
    }

    // -------------------------------------------------------- conversations

    /**
     * The user's conversations, latest activity first.
     *
     * @return array{conversations: array[], next_cursor: string|null}
     */
    public function conversations(Actor $actor, ?string $cursor = null, int $limit = 50, ?bool $archived = null): array
    {
        $limit = max(1, min(100, $limit));
        $offset = $cursor !== null ? max(0, (int) base64_decode($cursor, true)) : 0;
        $members = (new Member)->getTable();
        $convs = (new Conversation)->getTable();

        $query = Conversation::query()
            ->select("$convs.*", "$members.role as my_role", "$members.last_read_seq as my_last_read_seq", "$members.muted_until as my_muted_until", "$members.archived_at as my_archived_at")
            ->join($members, "$members.conversation_id", '=', "$convs.id")
            ->where("$members.user_id", $actor->id)
            ->whereNull("$members.left_at")
            ->orderByDesc("$convs.updated_at")
            ->orderByDesc("$convs.id");
        $this->scopeTenant($query, $actor, "$convs.tenant_id");
        if ($archived !== null) {
            $archived ? $query->whereNotNull("$members.archived_at") : $query->whereNull("$members.archived_at");
        }
        $rows = $query->offset($offset)->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $unread = $this->unreadCounts($actor, $rows->all());

        return [
            'conversations' => $rows->map(function (Conversation $c) use ($unread) {
                return $this->conversationJson($c, [
                    'role' => $c->getAttribute('my_role'),
                    'last_read_seq' => (int) $c->getAttribute('my_last_read_seq'),
                    'muted_until' => $c->getAttribute('my_muted_until'),
                    'archived_at' => $c->getAttribute('my_archived_at'),
                ], $unread[$c->id] ?? 0);
            })->values()->all(),
            'next_cursor' => $more ? base64_encode((string) ($offset + $limit)) : null,
        ];
    }

    /**
     * Starts a conversation. A direct conversation between the same two
     * people is returned instead of made twice.
     *
     * @param  string[]  $members  other user IDs
     * @return array{0: Conversation, 1: bool} the conversation and whether it is new
     */
    public function create(Actor $actor, string $type, array $members, array $fields = []): array
    {
        $members = array_values(array_unique(array_filter(array_map('strval', $members), function ($id) use ($actor) {
            return $id !== '' && $id !== $actor->id;
        })));
        if (! in_array($type, ['direct', 'group'], true)) {
            throw new ChatError('invalid', 'type must be direct or group.', ['type' => ['direct or group']]);
        }
        if ($type === 'direct' && count($members) !== 1) {
            throw new ChatError('invalid', 'A direct conversation has exactly one other member.', ['members' => ['exactly one other user']]);
        }
        $max = (int) ($this->config['max_members'] ?? 1000);
        if (count($members) + 1 > $max) {
            throw new ChatError('invalid', "A conversation has at most $max members.", ['members' => ["at most $max"]]);
        }
        foreach ($members as $id) {
            if (strlen($id) > 64 || ! $this->identity->exists($id)) {
                throw new ChatError('invalid', 'Unknown user.', ['members' => ["unknown user $id"]]);
            }
        }
        $this->authorize($actor, 'create', null);

        $directKey = null;
        if ($type === 'direct') {
            if ($this->blocked($actor->id, $members[0])) {
                throw ChatError::forbidden('You cannot message this user.');
            }
            $pair = [$actor->id, $members[0]];
            sort($pair, SORT_STRING);
            $directKey = sha1(json_encode([$actor->tenant, $pair]));
            if ($existing = $this->existingDirect($actor, $directKey)) {
                return [$existing, false];
            }
        }

        try {
            $conversation = $this->transaction(function () use ($actor, $type, $members, $fields, $directKey) {
                $now = Carbon::now();
                $c = Conversation::query()->create([
                    'tenant_id' => $actor->tenant,
                    'type' => $type,
                    'direct_key' => $directKey,
                    'title' => $type === 'group' ? ($fields['title'] ?? null) : null,
                    'visibility' => ($fields['visibility'] ?? 'private') === 'public' && $type === 'group' ? 'public' : 'private',
                    'metadata' => $fields['metadata'] ?? null,
                    'created_by' => $actor->id,
                    'last_seq' => 0,
                    'rev' => 0,
                ]);
                $rows = [['conversation_id' => $c->id, 'user_id' => $actor->id, 'role' => $type === 'group' ? 'owner' : 'member', 'joined_at' => $now]];
                foreach ($members as $id) {
                    $rows[] = ['conversation_id' => $c->id, 'user_id' => $id, 'role' => 'member', 'joined_at' => $now];
                }
                Member::query()->insert($rows);
                $this->outbox->record($this->userChannels(array_column($rows, 'user_id')), 'conversation', ['id' => $c->id, 'rev' => 0]);

                return $c;
            });
        } catch (QueryException $e) {
            // Two people opened the same direct conversation at once.
            if ($directKey !== null && self::isUniqueViolation($e) && ($existing = $this->existingDirect($actor, $directKey))) {
                return [$existing, false];
            }
            throw $e;
        }

        return [$conversation->fresh(), true];
    }

    /** @return array{0: Conversation, 1: Member} */
    public function open(Actor $actor, string $conversationId): array
    {
        $member = $this->membership($actor, $conversationId);
        if ($member === null) {
            throw ChatError::notFound();
        }

        return [$member->conversation, $member];
    }

    public function show(Actor $actor, string $conversationId): array
    {
        [$c, $me] = $this->open($actor, $conversationId);
        $unread = $this->unreadCounts($actor, [$c]);

        return $this->conversationJson($c, $me->toArray(), $unread[$c->id] ?? 0, $this->membersJson($c));
    }

    public function update(Actor $actor, string $conversationId, array $fields): array
    {
        [$c, $me] = $this->open($actor, $conversationId);
        $own = array_intersect_key($fields, ['muted_until' => true, 'archived' => true]);
        $shared = array_intersect_key($fields, ['title' => true, 'metadata' => true]);
        if ($shared !== [] && ($c->type !== 'group' || ! $me->canModerate())) {
            throw ChatError::forbidden('Only owners and admins change a group.');
        }
        $this->transaction(function () use ($c, $me, $own, $shared) {
            if (array_key_exists('muted_until', $own)) {
                $me->muted_until = $own['muted_until'] ? Carbon::parse($own['muted_until']) : null;
            }
            if (array_key_exists('archived', $own)) {
                $me->archived_at = $own['archived'] ? Carbon::now() : null;
            }
            $me->save();
            if ($shared !== []) {
                $rev = $this->bump($c->id, false)['rev'];
                Conversation::query()->whereKey($c->id)->update($shared + ['updated_at' => Carbon::now()]);
                $this->outbox->record([$this->channel($c->id)], 'conversation.updated', ['rev' => $rev]);
            }
        });

        return $this->show($actor, $conversationId);
    }

    public function members(Actor $actor, string $conversationId): array
    {
        [$c] = $this->open($actor, $conversationId);

        return $this->membersJson($c);
    }

    public function addMember(Actor $actor, string $conversationId, string $userId, string $role = 'member'): array
    {
        [$c, $me] = $this->open($actor, $conversationId);
        if ($c->type !== 'group' || ! $me->canModerate()) {
            throw ChatError::forbidden('Only owners and admins add members to a group.');
        }
        if (! in_array($role, ['admin', 'member'], true)) {
            throw new ChatError('invalid', 'role must be admin or member.', ['role' => ['admin or member']]);
        }
        if (strlen($userId) > 64 || ! $this->identity->exists($userId)) {
            throw new ChatError('invalid', 'Unknown user.', ['user_id' => ['unknown user']]);
        }
        $this->authorize($actor, 'addMember', $c);
        $this->transaction(function () use ($c, $userId, $role) {
            $existing = Member::query()->where('conversation_id', $c->id)->where('user_id', $userId)->lockForUpdate()->first();
            if ($existing && $existing->left_at === null) {
                return;
            }
            $now = Carbon::now();
            if ($existing) {
                $existing->forceFill(['left_at' => null, 'joined_at' => $now, 'role' => $role, 'last_read_seq' => $c->last_seq])->save();
            } else {
                Member::query()->create(['conversation_id' => $c->id, 'user_id' => $userId, 'role' => $role, 'joined_at' => $now, 'last_read_seq' => 0]);
            }
            $rev = $this->bump($c->id, false)['rev'];
            $this->outbox->record([$this->channel($c->id)], 'member.added', ['user' => $userId, 'rev' => $rev]);
            $this->outbox->record([$this->userChannel($userId)], 'conversation', ['id' => $c->id, 'rev' => $rev]);
        });

        return $this->membersJson($c->fresh());
    }

    /** Removes a member (owner/admin), or leaves (yourself). Access ends at once. */
    public function removeMember(Actor $actor, string $conversationId, string $userId): void
    {
        [$c, $me] = $this->open($actor, $conversationId);
        $self = $userId === $actor->id;
        if (! $self && ($c->type !== 'group' || ! $me->canModerate())) {
            throw ChatError::forbidden('Only owners and admins remove members.');
        }
        $this->authorize($actor, 'removeMember', $c);
        $this->transaction(function () use ($c, $userId) {
            $n = Member::query()->where('conversation_id', $c->id)->where('user_id', $userId)->whereNull('left_at')->update(['left_at' => Carbon::now()]);
            if ($n === 0) {
                throw ChatError::notFound('Member');
            }
            $rev = $this->bump($c->id, false)['rev'];
            $this->outbox->record([$this->channel($c->id)], 'member.removed', ['user' => $userId, 'rev' => $rev]);
            $this->outbox->record([$this->userChannel($userId)], 'conversation.removed', ['id' => $c->id]);
        });
        $this->outbox->terminateConnections($userId);
    }

    // ------------------------------------------------------------- messages

    /**
     * Messages after `after` and changes since `sinceRev` (spec "Sync").
     */
    public function sync(Actor $actor, string $conversationId, int $after = 0, int $sinceRev = 0, int $limit = 50): array
    {
        [$c] = $this->open($actor, $conversationId);
        $limit = max(1, min(100, $limit));
        $rows = Message::query()->where('conversation_id', $c->id)->where('seq', '>', $after)
            ->orderBy('seq')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $rev = $c->rev;
        $changes = collect();
        if ($sinceRev > 0 && $after > 0) {
            $changes = Message::query()->where('conversation_id', $c->id)->where('seq', '<=', $after)
                ->where('rev', '>', $sinceRev)->orderBy('rev')->limit(200 + 1)->get();
            if ($changes->count() > 200) {
                // Cut short: the page continues from the last change included.
                $changes = $changes->take(200);
                $rev = (int) $changes->last()->rev;
            }
        }

        return [
            'messages' => $this->messagesJson($rows->all()),
            'changes' => $this->messagesJson($changes->all()),
            'rev' => $rev,
            'last_seq' => $c->last_seq,
            'has_more' => $more,
        ];
    }

    /** The `limit` messages before `before`, oldest first. */
    public function history(Actor $actor, string $conversationId, int $before, int $limit = 50): array
    {
        [$c] = $this->open($actor, $conversationId);
        $limit = max(1, min(100, $limit));
        $rows = Message::query()->where('conversation_id', $c->id)->where('seq', '<', $before)
            ->orderByDesc('seq')->limit($limit)->get()->reverse()->values();

        return ['messages' => $this->messagesJson($rows->all()), 'rev' => $c->rev, 'last_seq' => $c->last_seq, 'has_more' => $rows->isNotEmpty() && $rows->first()->seq > 1];
    }

    /**
     * Stores a message. The same sender and client_id returns the stored
     * message instead of a second one.
     *
     * @return array{0: array, 1: bool} the message and whether it is new
     */
    public function send(Actor $actor, string $conversationId, string $text, array $extra = []): array
    {
        [$c] = $this->open($actor, $conversationId);
        $text = $this->cleanText($text);
        $clientId = isset($extra['client_id']) ? substr((string) $extra['client_id'], 0, 64) : null;
        if ($clientId !== null && ($dup = $this->byClientId($c->id, $actor->id, $clientId))) {
            return [$this->messageJson($dup), false];
        }
        if ($c->type === 'direct' && ($other = $this->otherMember($c, $actor->id)) && $this->blocked($actor->id, $other)) {
            throw ChatError::forbidden('You cannot message this user.');
        }
        $this->authorize($actor, 'send', $c);
        $replyTo = isset($extra['reply_to']) ? (int) $extra['reply_to'] : null;
        if ($replyTo !== null && ($replyTo < 1 || $replyTo > $c->last_seq)) {
            throw new ChatError('invalid', 'reply_to is not a message of this conversation.', ['reply_to' => ['unknown message']]);
        }
        $attachments = array_values(array_unique(array_map('strval', (array) ($extra['attachments'] ?? []))));
        $mentions = $this->mentions($c, (array) ($extra['mentions'] ?? []));

        try {
            $message = $this->transaction(function () use ($actor, $c, $text, $extra, $clientId, $replyTo, $attachments, $mentions) {
                ['seq' => $seq, 'rev' => $rev] = $this->bump($c->id, true);
                $m = Message::query()->create([
                    'conversation_id' => $c->id,
                    'seq' => $seq,
                    'rev' => $rev,
                    'sender_id' => $actor->id,
                    'kind' => 'text',
                    'text' => $text,
                    'metadata' => isset($extra['metadata']) && is_array($extra['metadata']) ? $extra['metadata'] : null,
                    'reply_to_seq' => $replyTo,
                    'client_id' => $clientId,
                    'created_at' => Carbon::now(),
                ]);
                if ($attachments !== []) {
                    $n = Attachment::query()->whereIn('id', $attachments)->where('conversation_id', $c->id)
                        ->where('uploader_id', $actor->id)->whereNull('message_id')->update(['message_id' => $m->id]);
                    if ($n !== count($attachments)) {
                        throw new ChatError('invalid', 'Unknown attachment.', ['attachments' => ['unknown or already sent']]);
                    }
                }
                foreach ($mentions as $userId) {
                    Mention::query()->create(['message_id' => $m->id, 'user_id' => $userId]);
                }
                // My own message counts as read.
                Member::query()->where('conversation_id', $c->id)->where('user_id', $actor->id)->update(['last_read_seq' => $seq]);
                $this->outbox->record([$this->channel($c->id)], 'message', ['seq' => $seq, 'from' => $actor->id, 'rev' => $rev]);
                $this->notifyMembers($c, $rev);

                return $m;
            });
        } catch (QueryException $e) {
            // The same client_id raced itself: the other request stored it.
            if ($clientId !== null && self::isUniqueViolation($e) && ($dup = $this->byClientId($c->id, $actor->id, $clientId))) {
                return [$this->messageJson($dup), false];
            }
            throw $e;
        }

        return [$this->messageJson($message->fresh()), true];
    }

    /** A system message from your server (no sender), e.g. "Ana joined". */
    public function system(string $conversationId, string $text, array $metadata = []): array
    {
        $c = Conversation::query()->findOrFail($conversationId);
        $message = $this->transaction(function () use ($c, $text, $metadata) {
            ['seq' => $seq, 'rev' => $rev] = $this->bump($c->id, true);
            $m = Message::query()->create([
                'conversation_id' => $c->id, 'seq' => $seq, 'rev' => $rev, 'sender_id' => null, 'kind' => 'system',
                'text' => $this->cleanText($text), 'metadata' => $metadata ?: null, 'created_at' => Carbon::now(),
            ]);
            $this->outbox->record([$this->channel($c->id)], 'message', ['seq' => $seq, 'rev' => $rev]);

            return $m;
        });

        return $this->messageJson($message->fresh());
    }

    public function edit(Actor $actor, string $conversationId, int $seq, string $text, ?array $metadata = null): array
    {
        [$c] = $this->open($actor, $conversationId);
        $m = $this->message($c, $seq);
        if ($m->sender_id !== $actor->id) {
            throw ChatError::forbidden('Only the sender edits a message.');
        }
        if ($m->deleted_at !== null) {
            throw new ChatError('conflict', 'This message was deleted.');
        }
        $this->authorize($actor, 'edit', $c);
        $text = $this->cleanText($text);
        $this->transaction(function () use ($c, $m, $text, $metadata) {
            $rev = $this->bump($c->id, false)['rev'];
            $fields = ['text' => $text, 'rev' => $rev, 'edited_at' => Carbon::now()];
            if ($metadata !== null) {
                $fields['metadata'] = $metadata;
            }
            $m->forceFill($fields)->save();
            $this->outbox->record([$this->channel($c->id)], 'message.updated', ['seq' => $m->seq, 'rev' => $rev]);
        });

        return $this->messageJson($m->fresh());
    }

    /** Withdraws a message: it keeps its seq; text, metadata, reactions and files go. */
    public function delete(Actor $actor, string $conversationId, int $seq): array
    {
        [$c, $me] = $this->open($actor, $conversationId);
        $m = $this->message($c, $seq);
        if ($m->sender_id !== $actor->id && ! $me->canModerate()) {
            throw ChatError::forbidden('Only the sender or an admin deletes a message.');
        }
        $this->authorize($actor, 'delete', $c);
        if ($m->deleted_at === null) {
            $files = [];
            $this->transaction(function () use ($c, $m, &$files) {
                $rev = $this->bump($c->id, false)['rev'];
                $m->forceFill(['text' => '', 'metadata' => null, 'rev' => $rev, 'deleted_at' => Carbon::now()])->save();
                Reaction::query()->where('message_id', $m->id)->delete();
                Mention::query()->where('message_id', $m->id)->delete();
                $files = Attachment::query()->where('message_id', $m->id)->get(['disk', 'path'])->all();
                Attachment::query()->where('message_id', $m->id)->delete();
                $this->outbox->record([$this->channel($c->id)], 'message.deleted', ['seq' => $m->seq, 'rev' => $rev]);
            });
            foreach ($files as $file) {
                try {
                    Storage::disk($file->disk)->delete($file->path);
                } catch (Throwable $e) {
                    // The row is gone; a leftover file is pruned by the app's storage policy.
                }
            }
        }

        return $this->messageJson($m->fresh());
    }

    public function react(Actor $actor, string $conversationId, int $seq, string $emoji, bool $on = true): array
    {
        [$c] = $this->open($actor, $conversationId);
        $m = $this->message($c, $seq);
        $emoji = trim($emoji);
        if ($emoji === '' || mb_strlen($emoji) > 16 || strlen($emoji) > 32) {
            throw new ChatError('invalid', 'emoji is required (at most 16 characters).', ['emoji' => ['invalid']]);
        }
        if ($m->deleted_at !== null) {
            throw new ChatError('conflict', 'This message was deleted.');
        }
        $this->authorize($actor, 'react', $c);
        $this->transaction(function () use ($actor, $c, $m, $emoji, $on) {
            if ($on) {
                $changed = Reaction::query()->insertOrIgnore([
                    'message_id' => $m->id, 'user_id' => $actor->id, 'emoji' => $emoji, 'created_at' => Carbon::now(),
                ]) > 0;
            } else {
                $changed = Reaction::query()->where('message_id', $m->id)->where('user_id', $actor->id)->where('emoji', $emoji)->delete() > 0;
            }
            if ($changed) {
                $rev = $this->bump($c->id, false)['rev'];
                $m->forceFill(['rev' => $rev])->save();
                $this->outbox->record([$this->channel($c->id)], 'reaction', ['seq' => $m->seq, 'rev' => $rev]);
            }
        });

        return $this->messageJson($m->fresh());
    }

    /** Marks read up to seq; never moves backwards. */
    public function read(Actor $actor, string $conversationId, int $seq): array
    {
        [$c, $me] = $this->open($actor, $conversationId);
        $target = min(max(0, $seq), $c->last_seq);
        if ($target > $me->last_read_seq) {
            $this->transaction(function () use ($c, $me, $actor, $target) {
                $n = Member::query()->whereKey($me->id)->where('last_read_seq', '<', $target)->update(['last_read_seq' => $target]);
                if ($n > 0) {
                    $this->outbox->record([$this->channel($c->id)], 'read', ['user' => $actor->id, 'seq' => $target]);
                }
            });
            $me->refresh();
        }
        $unread = $this->unreadCounts($actor, [$c]);

        return ['last_read_seq' => $me->last_read_seq, 'unread' => $unread[$c->id] ?? 0];
    }

    /** An ephemeral typing hint (not stored, not through the outbox). */
    public function typing(Actor $actor, string $conversationId): void
    {
        [$c] = $this->open($actor, $conversationId);
        $this->outbox->publishNow([$this->channel($c->id)], 'typing', ['from' => $actor->id]);
    }

    public function search(Actor $actor, string $conversationId, string $q, int $limit = 50): array
    {
        [$c] = $this->open($actor, $conversationId);
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            throw new ChatError('invalid', 'Search for at least 2 characters.', ['q' => ['min 2']]);
        }
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';
        $rows = Message::query()->where('conversation_id', $c->id)->whereNull('deleted_at')
            ->where('text', 'like', $like)->orderByDesc('seq')->limit(max(1, min(100, $limit)))->get();

        return ['messages' => $this->messagesJson($rows->all())];
    }

    // ---------------------------------------------------------- attachments

    public function upload(Actor $actor, string $conversationId, UploadedFile $file): array
    {
        [$c] = $this->open($actor, $conversationId);
        $cfg = $this->config['attachments'] ?? [];
        $maxKb = (int) ($cfg['max_kb'] ?? 10240);
        if ($file->getSize() > $maxKb * 1024) {
            throw new ChatError('too_large', "Files are at most $maxKb KB.");
        }
        $mime = (string) ($file->getMimeType() ?: 'application/octet-stream');
        $allowed = $cfg['mimes'] ?? null;
        if (is_array($allowed) && $allowed !== [] && ! $this->mimeAllowed($mime, $allowed)) {
            throw new ChatError('invalid', 'This type of file is not allowed.', ['file' => ['type not allowed']]);
        }
        $this->authorize($actor, 'upload', $c);
        $disk = $cfg['disk'] ?? config('filesystems.default');
        $path = $file->store(trim($cfg['path'] ?? 'hibira-chat', '/').'/'.$c->id, ['disk' => $disk]);
        if ($path === false) {
            throw new ChatError('error', 'The file could not be stored.');
        }
        $a = Attachment::query()->create([
            'conversation_id' => $c->id, 'uploader_id' => $actor->id, 'disk' => $disk, 'path' => $path,
            'name' => mb_substr($file->getClientOriginalName() ?: 'file', 0, 200), 'mime' => $mime, 'size' => (int) $file->getSize(),
            'created_at' => Carbon::now(),
        ]);

        return $this->attachmentJson($a);
    }

    /** The attachment, for a current member of its conversation only. */
    public function attachment(Actor $actor, string $attachmentId): Attachment
    {
        $a = Attachment::query()->find($attachmentId);
        if ($a === null || $this->membership($actor, $a->conversation_id) === null) {
            throw ChatError::notFound('Attachment');
        }
        if ($a->message_id === null && $a->uploader_id !== $actor->id) {
            throw ChatError::notFound('Attachment');
        }

        return $a;
    }

    // ------------------------------------------------------------- blocking

    public function block(Actor $actor, string $userId, bool $on = true): void
    {
        if ($on) {
            Block::query()->insertOrIgnore(['user_id' => $actor->id, 'blocked_id' => $userId, 'created_at' => Carbon::now()]);
        } else {
            Block::query()->where('user_id', $actor->id)->where('blocked_id', $userId)->delete();
        }
    }

    // ------------------------------------------------------------ internals

    protected function db(): ConnectionInterface
    {
        return DB::connection($this->config['connection'] ?? null);
    }

    protected function transaction(callable $fn)
    {
        return $this->db()->transaction($fn, 3);
    }

    /**
     * Allocates the next seq (for a new message) and rev atomically: the
     * UPDATE takes the row's write lock in every database, so concurrent
     * writers queue up instead of reading the same number.
     *
     * @return array{seq: int, rev: int}
     */
    protected function bump(string $conversationId, bool $message): array
    {
        $table = (new Conversation)->getTable();
        $db = $this->db();
        $now = Carbon::now();
        $fields = ['rev' => $db->raw('rev + 1'), 'updated_at' => $now];
        if ($message) {
            $fields['last_seq'] = $db->raw('last_seq + 1');
            $fields['last_message_at'] = $now;
        }
        $db->table($table)->where('id', $conversationId)->update($fields);
        $row = $db->table($table)->where('id', $conversationId)->first(['last_seq', 'rev']);

        return ['seq' => (int) $row->last_seq, 'rev' => (int) $row->rev];
    }

    protected function membership(Actor $actor, string $conversationId): ?Member
    {
        if ($conversationId === '' || strlen($conversationId) > 64) {
            return null;
        }
        $member = Member::query()->with('conversation')->where('conversation_id', $conversationId)
            ->where('user_id', $actor->id)->whereNull('left_at')->first();
        if ($member === null || $member->conversation === null) {
            return null;
        }
        if ($this->tenants !== null && $member->conversation->tenant_id !== $actor->tenant) {
            return null;
        }

        return $member;
    }

    protected function scopeTenant(Builder $query, Actor $actor, string $column): void
    {
        if ($this->tenants !== null) {
            $actor->tenant === null ? $query->whereNull($column) : $query->where($column, $actor->tenant);
        }
    }

    protected function existingDirect(Actor $actor, string $key): ?Conversation
    {
        $c = Conversation::query()->where('direct_key', $key)->first();
        if ($c === null) {
            return null;
        }
        // Someone who left a direct conversation gets back in.
        Member::query()->where('conversation_id', $c->id)->where('user_id', $actor->id)->whereNotNull('left_at')->update(['left_at' => null]);

        return $c;
    }

    protected function message(Conversation $c, int $seq): Message
    {
        $m = Message::query()->where('conversation_id', $c->id)->where('seq', $seq)->first();
        if ($m === null) {
            throw ChatError::notFound('Message');
        }

        return $m;
    }

    protected function byClientId(string $conversationId, string $sender, string $clientId): ?Message
    {
        return Message::query()->where('conversation_id', $conversationId)->where('sender_id', $sender)->where('client_id', $clientId)->first();
    }

    protected function otherMember(Conversation $c, string $me): ?string
    {
        return Member::query()->where('conversation_id', $c->id)->where('user_id', '!=', $me)->value('user_id');
    }

    protected function blocked(string $a, string $b): bool
    {
        return Block::query()->where(function ($q) use ($a, $b) {
            $q->where('user_id', $a)->where('blocked_id', $b);
        })->orWhere(function ($q) use ($a, $b) {
            $q->where('user_id', $b)->where('blocked_id', $a);
        })->exists();
    }

    /** @return string[] mentioned user IDs that are members */
    protected function mentions(Conversation $c, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids))));
        if ($ids === []) {
            return [];
        }

        return Member::query()->where('conversation_id', $c->id)->whereNull('left_at')->whereIn('user_id', array_slice($ids, 0, 50))->pluck('user_id')->all();
    }

    protected function notifyMembers(Conversation $c, int $rev): void
    {
        $limit = (int) ($this->config['user_hints_max_members'] ?? 100);
        $ids = Member::query()->where('conversation_id', $c->id)->whereNull('left_at')->limit($limit + 1)->pluck('user_id')->all();
        // Big groups skip per-user hints; their lists catch up on the next poll.
        if (count($ids) <= $limit) {
            $this->outbox->record($this->userChannels($ids), 'conversation', ['id' => $c->id, 'rev' => $rev]);
        }
    }

    /** @return string[] */
    protected function userChannels(array $ids): array
    {
        return array_map(function ($id) {
            return $this->userChannel((string) $id);
        }, $ids);
    }

    protected function cleanText(string $text): string
    {
        $text = trim(str_replace("\0", '', $text));
        $max = (int) ($this->config['max_length'] ?? 4000);
        if ($text === '') {
            throw new ChatError('invalid', 'text is required.', ['text' => ['required']]);
        }
        if (mb_strlen($text) > $max) {
            throw new ChatError('invalid', "text is at most $max characters.", ['text' => ["max $max"]]);
        }

        return $text;
    }

    protected function mimeAllowed(string $mime, array $allowed): bool
    {
        foreach ($allowed as $pattern) {
            if ($pattern === $mime || (substr($pattern, -2) === '/*' && strpos($mime, substr($pattern, 0, -1)) === 0)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Your own rules on top: define Gate::define('hibira-chat', fn ($user,
     * string $action, ?Conversation $c) => ...) and a false answer is a 403.
     */
    protected function authorize(Actor $actor, string $action, ?Conversation $c): void
    {
        if ($actor->user !== null && Gate::has('hibira-chat') && ! Gate::forUser($actor->user)->allows('hibira-chat', [$action, $c])) {
            throw ChatError::forbidden('Not allowed.');
        }
    }

    /** @param Conversation[] $conversations */
    protected function unreadCounts(Actor $actor, array $conversations): array
    {
        if ($conversations === []) {
            return [];
        }
        $messages = (new Message)->getTable();
        $members = (new Member)->getTable();

        return $this->db()->table($messages)
            ->join($members, function ($j) use ($messages, $members, $actor) {
                $j->on("$members.conversation_id", '=', "$messages.conversation_id")->where("$members.user_id", '=', $actor->id);
            })
            ->whereIn("$messages.conversation_id", array_map(function ($c) {
                return $c->id;
            }, $conversations))
            ->whereColumn("$messages.seq", '>', "$members.last_read_seq")
            ->whereNull("$messages.deleted_at")
            ->where("$messages.kind", 'text')
            ->where(function ($q) use ($messages, $actor) {
                $q->whereNull("$messages.sender_id")->orWhere("$messages.sender_id", '!=', $actor->id);
            })
            ->groupBy("$messages.conversation_id")
            ->selectRaw("$messages.conversation_id as cid, count(*) as n")
            ->pluck('n', 'cid')->map(function ($n) {
                return (int) $n;
            })->all();
    }

    public static function isUniqueViolation(QueryException $e): bool
    {
        $state = (string) ($e->errorInfo[0] ?? $e->getCode());

        return in_array($state, ['23000', '23505'], true) || stripos($e->getMessage(), 'unique') !== false;
    }

    // ----------------------------------------------------------------- json

    protected function conversationJson(Conversation $c, array $me, int $unread, ?array $members = null): array
    {
        $out = [
            'id' => $c->id,
            'type' => $c->type,
            'title' => $c->title,
            'visibility' => $c->visibility,
            'metadata' => $c->metadata,
            'last_seq' => (int) $c->last_seq,
            'rev' => (int) $c->rev,
            'unread' => $unread,
            'last_read_seq' => (int) ($me['last_read_seq'] ?? 0),
            'last_message_at' => $c->last_message_at ? $c->last_message_at->toIso8601ZuluString() : null,
            'role' => $me['role'] ?? 'member',
            'muted' => ! empty($me['muted_until']) && Carbon::parse($me['muted_until'])->isFuture(),
            'archived' => ! empty($me['archived_at']),
            'channel' => $this->channel($c->id),
        ];
        if ($members !== null) {
            $out['members'] = $members;
        }

        return $out;
    }

    protected function membersJson(Conversation $c): array
    {
        $rows = Member::query()->where('conversation_id', $c->id)->whereNull('left_at')->orderBy('id')->get();
        $profiles = $this->identity->profiles($rows->pluck('user_id')->all());

        return $rows->map(function (Member $m) use ($profiles) {
            return array_filter([
                'user_id' => $m->user_id,
                'role' => $m->role,
                'name' => $profiles[$m->user_id]['name'] ?? null,
                'last_read_seq' => (int) $m->last_read_seq,
                'joined_at' => $m->joined_at ? $m->joined_at->toIso8601ZuluString() : null,
            ], function ($v) {
                return $v !== null;
            });
        })->values()->all();
    }

    /** @param Message[] $messages */
    public function messagesJson(array $messages): array
    {
        if ($messages === []) {
            return [];
        }
        $ids = array_map(function ($m) {
            return $m->id;
        }, $messages);
        $reactions = Reaction::query()->whereIn('message_id', $ids)->orderBy('id')->get()->groupBy('message_id');
        $files = Attachment::query()->whereIn('message_id', $ids)->get()->groupBy('message_id');
        $mentions = Mention::query()->whereIn('message_id', $ids)->get()->groupBy('message_id');
        $profiles = $this->identity->profiles(array_values(array_filter(array_map(function ($m) {
            return $m->sender_id;
        }, $messages))));

        return array_map(function (Message $m) use ($reactions, $files, $mentions, $profiles) {
            return $this->messageArray($m, $reactions[$m->id] ?? collect(), $files[$m->id] ?? collect(), $mentions[$m->id] ?? collect(), $profiles);
        }, $messages);
    }

    public function messageJson(Message $m): array
    {
        return $this->messagesJson([$m])[0];
    }

    protected function messageArray(Message $m, $reactions, $files, $mentions, array $profiles): array
    {
        $byEmoji = [];
        foreach ($reactions as $r) {
            $byEmoji[$r->emoji][] = $r->user_id;
        }
        $out = [
            'id' => $m->id,
            'seq' => (int) $m->seq,
            'rev' => (int) $m->rev,
            'sender' => $m->sender_id,
            'kind' => $m->kind,
            'text' => (string) $m->text,
            'metadata' => $m->metadata,
            'reply_to' => $m->reply_to_seq,
            'client_id' => $m->client_id,
            'reactions' => (object) $byEmoji,
            'attachments' => $files->map(function ($a) {
                return $this->attachmentJson($a);
            })->values()->all(),
            'mentions' => $mentions->pluck('user_id')->values()->all(),
            'created_at' => $m->created_at ? $m->created_at->toIso8601ZuluString() : null,
            'edited_at' => $m->edited_at ? $m->edited_at->toIso8601ZuluString() : null,
            'deleted_at' => $m->deleted_at ? $m->deleted_at->toIso8601ZuluString() : null,
        ];
        if ($m->sender_id !== null && isset($profiles[$m->sender_id]['name'])) {
            $out['name'] = $profiles[$m->sender_id]['name'];
        }

        return $out;
    }

    protected function attachmentJson(Attachment $a): array
    {
        $route = 'hibira.chat.local.attachment';

        return [
            'id' => $a->id,
            'name' => $a->name,
            'mime' => $a->mime,
            'size' => (int) $a->size,
            'url' => app('router')->has($route) ? route($route, ['attachment' => $a->id]) : null,
        ];
    }
}
