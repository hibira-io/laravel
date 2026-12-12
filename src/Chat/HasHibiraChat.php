<?php

namespace Hibira\Laravel\Chat;

/**
 * Add to your User model: the user's chat ID, display name, user token and
 * conversations, and starting a direct chat with others.
 *
 *     $conversation = $teacher->startHibiraChat([$parent]);
 *     $teacher->sendHibiraChatMessage($conversation['conversation']['id'], 'Hello!');
 */
trait HasHibiraChat
{
    /** The user ID in Hibira Chat and pusher.signin(); the auth identifier unless you override it. */
    public function hibiraChatId(): string
    {
        return (string) $this->getAuthIdentifier();
    }

    /** The name shown next to this user's messages. */
    public function hibiraChatName(): ?string
    {
        $name = $this->getAttribute('name');

        return $name === null ? null : (string) $name;
    }

    /** @return array{token: string, expires_at: int, user_id: string} */
    public function hibiraChatToken(int $ttl = 3600): array
    {
        return app('hibira.chat')->userToken($this->hibiraChatId(), $ttl);
    }

    /** This user's conversations, latest activity first, with unread counts and the last message. */
    public function hibiraConversations(?int $limit = null, ?string $before = null): array
    {
        return app('hibira.chat')->userConversations($this->hibiraChatId(), $limit, $before);
    }

    /**
     * The direct conversation between this user and $others (users or IDs),
     * created the first time. The same people always get the same
     * conversation.
     *
     * @param iterable<mixed> $others
     */
    public function startHibiraChat($others, array $fields = []): array
    {
        $ids = [$this->hibiraChatId()];
        foreach ($others as $other) {
            $ids[] = is_object($other) && method_exists($other, 'hibiraChatId')
                ? $other->hibiraChatId()
                : (string) (is_object($other) ? $other->getAuthIdentifier() : $other);
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);

        $id = 'dm-'.substr(hash('sha256', implode("\n", $ids)), 0, 32);
        $chat = app('hibira.chat');

        return $chat->getConversation($id) ?? $chat->putConversation($id, ['members' => $ids] + $fields);
    }

    /** Posts a message as this user, with their name. */
    public function sendHibiraChatMessage(string $conversationId, string $text, array $fields = []): array
    {
        $name = $this->hibiraChatName();

        return app('hibira.chat')->sendMessage(
            $conversationId,
            $this->hibiraChatId(),
            $text,
            $fields + ($name === null ? [] : ['name' => $name])
        );
    }
}
