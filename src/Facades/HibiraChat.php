<?php

namespace Hibira\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * The Hibira Chat API.
 *
 * @method static array putConversation(string $conversationId, array $fields)
 * @method static array|null getConversation(string $conversationId)
 * @method static array deleteConversation(string $conversationId)
 * @method static array addMembers(string $conversationId, iterable $userIds)
 * @method static array removeMember(string $conversationId, string $userId)
 * @method static array setRole(string $conversationId, string $userId, string $role)
 * @method static array syncMembers(string $conversationId, iterable $userIds, array $fields = [])
 * @method static array sendMessage(string $conversationId, string $userId, ?string $text, array $fields = [])
 * @method static array systemMessage(string $conversationId, string $text, array $fields = [])
 * @method static array messages(string $conversationId, ?int $after = null, ?int $limit = null, ?int $last = null)
 * @method static array markRead(string $conversationId, string $userId, int $seq)
 * @method static array userConversations(string $userId, ?int $limit = null, ?string $before = null, bool $lastMessage = true)
 * @method static array usage()
 * @method static array userToken(string $userId, int $ttl = 3600, ?string $conversationId = null)
 * @method static array signIn(string $socketId, string $userId, array $userInfo = [])
 * @method static array request(string $method, string $path, array $query = [], ?array $body = null)
 *
 * @see \Hibira\Laravel\Chat\Chat
 */
class HibiraChat extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'hibira.chat';
    }
}
