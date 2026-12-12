<?php

namespace Hibira\Laravel\Chat;

use GuzzleHttp\Client as GuzzleClient;
use Hibira\Laravel\Exceptions\MissingCredentials;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The Hibira Chat API (https://hibira.io/chat-api): conversations with
 * stored history, members, read receipts and offline push. Your server
 * creates conversations and changes members; browsers and apps read and
 * write as their own user with userToken() and receive chat.* events after
 * pusher.signin().
 */
class Chat
{
    /** @var array */
    protected $config;

    /** @var GuzzleClient|null */
    protected $http;

    public function __construct(array $config, ?GuzzleClient $http = null)
    {
        $this->config = $config;
        $this->http = $http;
    }

    /** Creates or replaces a conversation: name, metadata, members, roles, watchers. */
    public function putConversation(string $conversationId, array $fields): array
    {
        return $this->request('PUT', '/conversations/'.self::segment($conversationId), [], $fields);
    }

    /** The conversation, or null when there is none with that ID. */
    public function getConversation(string $conversationId): ?array
    {
        try {
            return $this->request('GET', '/conversations/'.self::segment($conversationId));
        } catch (ChatException $e) {
            if ($e->getCode() === 404) {
                return null;
            }
            throw $e;
        }
    }

    /** Deletes a conversation with its members, messages and files. One that is already gone is fine. */
    public function deleteConversation(string $conversationId): array
    {
        try {
            return $this->request('DELETE', '/conversations/'.self::segment($conversationId));
        } catch (ChatException $e) {
            if ($e->getCode() === 404) {
                return [];
            }
            throw $e;
        }
    }

    /** @param iterable<string|int> $userIds */
    public function addMembers(string $conversationId, $userIds): array
    {
        return $this->request('POST', '/conversations/'.self::segment($conversationId).'/members', [], [
            'user_ids' => self::ids($userIds),
        ]);
    }

    public function removeMember(string $conversationId, string $userId): array
    {
        return $this->request('DELETE', '/conversations/'.self::segment($conversationId).'/members/'.self::segment($userId));
    }

    /** A member's role ("teacher", "agent"...); "" for none. Messages can be limited to roles. */
    public function setRole(string $conversationId, string $userId, string $role): array
    {
        return $this->request('PUT', '/conversations/'.self::segment($conversationId).'/members/'.self::segment($userId), [], ['role' => $role]);
    }

    /**
     * Makes the members exactly $userIds, creating the conversation when it
     * does not exist yet. For a class, team or group kept in your database.
     *
     * @param iterable<string|int> $userIds
     * @param array $fields name, metadata... used when the conversation is created
     * @return array{added: list<string>, removed: list<string>}
     */
    public function syncMembers(string $conversationId, $userIds, array $fields = []): array
    {
        $wanted = self::ids($userIds);
        $current = $this->getConversation($conversationId);

        if ($current === null) {
            $this->putConversation($conversationId, ['members' => $wanted] + $fields);

            return ['added' => $wanted, 'removed' => []];
        }

        $have = array_map(function ($member) {
            return (string) $member['user_id'];
        }, $current['conversation']['members'] ?? []);
        $added = array_values(array_diff($wanted, $have));
        $removed = array_values(array_diff($have, $wanted));

        if ($added !== []) {
            $this->addMembers($conversationId, $added);
        }
        foreach ($removed as $userId) {
            $this->removeMember($conversationId, $userId);
        }

        return ['added' => $added, 'removed' => $removed];
    }

    /**
     * Posts a message as a member. $fields may add name, metadata, push
     * ("offline", "always", "never"), push_title, push_url, visible_to,
     * reply_to, mentions and idempotency_key.
     */
    public function sendMessage(string $conversationId, string $userId, ?string $text, array $fields = []): array
    {
        $body = ['user_id' => $userId];
        if ($text !== null) {
            $body['text'] = $text;
        }

        return $this->request('POST', '/conversations/'.self::segment($conversationId).'/messages', [], $body + $fields);
    }

    /** A message with no sender, such as "Ms Raman added Arjun". */
    public function systemMessage(string $conversationId, string $text, array $fields = []): array
    {
        return $this->request('POST', '/conversations/'.self::segment($conversationId).'/system', [], ['text' => $text] + $fields);
    }

    /** Messages oldest first after a seq (0 for the start), or the newest $last. */
    public function messages(string $conversationId, ?int $after = null, ?int $limit = null, ?int $last = null): array
    {
        return $this->request('GET', '/conversations/'.self::segment($conversationId).'/messages', [
            'after' => $after, 'limit' => $limit, 'last' => $last,
        ]);
    }

    public function markRead(string $conversationId, string $userId, int $seq): array
    {
        return $this->request('POST', '/conversations/'.self::segment($conversationId).'/read', [], ['user_id' => $userId, 'seq' => $seq]);
    }

    /** A user's conversations, latest activity first, each with unread (and last_message). */
    public function userConversations(string $userId, ?int $limit = null, ?string $before = null, bool $lastMessage = true): array
    {
        return $this->request('GET', '/users/'.self::segment($userId).'/conversations', [
            'limit' => $limit, 'before' => $before, 'include' => $lastMessage ? 'last_message' : null,
        ]);
    }

    /** The month's active users and translations against the plan. */
    public function usage(): array
    {
        return $this->request('GET', '/usage');
    }

    /**
     * A user token for the client routes (/apps/APP_ID/chat/me) and the UI
     * kits: an HS256 JWT signed with the app secret, made here without a
     * request. $conversationId limits it to one conversation.
     *
     * @return array{token: string, expires_at: int, user_id: string}
     */
    public function userToken(string $userId, int $ttl = 3600, ?string $conversationId = null): array
    {
        $this->requireCredentials();
        if ($ttl < 60 || $ttl > 30 * 86400) {
            throw new \InvalidArgumentException('A user token lives from 60 seconds to 30 days.');
        }

        $expires = time() + $ttl;
        $claims = ['sub' => $userId, 'exp' => $expires];
        if ($conversationId !== null) {
            $claims['conv'] = $conversationId;
        }
        $header = self::base64url(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $payload = self::base64url(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $signature = self::base64url(hash_hmac('sha256', $header.'.'.$payload, (string) $this->config['secret'], true));

        return ['token' => $header.'.'.$payload.'.'.$signature, 'expires_at' => $expires, 'user_id' => $userId];
    }

    /**
     * The answer to pusher.signin() for $userId: the client then receives
     * chat.* events on #server-to-user-<id> without channel authorization.
     *
     * @return array{auth: string, user_data: string}
     */
    public function signIn(string $socketId, string $userId, array $userInfo = []): array
    {
        $this->requireCredentials();
        if (! preg_match('/^\d+\.\d+$/', $socketId)) {
            throw new \InvalidArgumentException('Invalid socket ID.');
        }

        $user = ['id' => $userId];
        if ($userInfo !== []) {
            $user['user_info'] = $userInfo;
        }
        $userData = json_encode($user, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $signature = hash_hmac('sha256', $socketId.'::user::'.$userData, (string) $this->config['secret']);

        return ['auth' => $this->config['key'].':'.$signature, 'user_data' => $userData];
    }

    /**
     * Any Chat API call, signed. $path is relative to /apps/APP_ID/chat, such
     * as "/conversations/c1/typing".
     *
     * @throws ChatException
     */
    public function request(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $this->requireCredentials();
        $method = strtoupper($method);
        if ($body === null && in_array($method, ['POST', 'PUT'], true)) {
            $body = [];
        }

        $path = '/apps/'.$this->config['app_id'].'/chat/'.ltrim($path, '/');
        $json = $body === null ? '' : json_encode($body === [] ? new \stdClass() : $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $params = [];
        foreach ($query as $key => $value) {
            if ($value !== null) {
                $params[$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }
        }
        $params += [
            'auth_key' => (string) $this->config['key'],
            'auth_timestamp' => (string) time(),
            'auth_version' => '1.0',
        ];
        if ($json !== '') {
            $params['body_md5'] = md5($json);
        }
        ksort($params);
        // Hibira checks the signature over the decoded path.
        $params['auth_signature'] = hash_hmac('sha256', $method."\n".rawurldecode($path)."\n".self::queryString($params), (string) $this->config['secret']);

        $url = $this->baseUrl().$path.'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        try {
            [$status, $raw] = $this->send($method, $url, $json);
        } catch (Throwable $e) {
            throw new ChatException('Hibira did not answer: '.$e->getMessage(), 0, $e);
        }

        $data = json_decode($raw, true);
        if ($status >= 400) {
            $message = is_array($data) ? ($data['error'] ?? null) : null;
            throw new ChatException($message ?: (trim($raw) ?: "HTTP $status"), $status);
        }

        return is_array($data) ? $data : [];
    }

    /**
     * Where browsers and apps call the Chat API themselves with a user token
     * (Authorization: Bearer), such as https://ws.hibira.io/apps/123/chat/me.
     */
    public function clientUrl(): string
    {
        $this->requireCredentials();

        return $this->baseUrl().'/apps/'.rawurlencode((string) $this->config['app_id']).'/chat/me';
    }

    /** https://ws.hibira.io, or the host and port from config/hibira.php. */
    public function baseUrl(): string
    {
        $scheme = $this->config['scheme'] ?? 'https';
        $host = $this->config['host'] ?? 'ws.hibira.io';
        $port = (int) ($this->config['port'] ?? ($scheme === 'https' ? 443 : 80));

        return $scheme.'://'.$host.($port === ($scheme === 'https' ? 443 : 80) ? '' : ':'.$port);
    }

    protected function requireCredentials(): void
    {
        foreach (['app_id', 'key', 'secret'] as $name) {
            if (blank($this->config[$name] ?? null)) {
                throw MissingCredentials::realtime($name);
            }
        }
    }

    /**
     * Laravel's HTTP client when there is one (so Http::fake() works in your
     * tests), Guzzle otherwise.
     *
     * @return array{0: int, 1: string} status and body
     */
    protected function send(string $method, string $url, string $json): array
    {
        $timeout = (float) ($this->config['chat']['timeout'] ?? 15);

        if ($this->http === null && class_exists(Http::class) && method_exists(PendingRequest::class, 'withBody')) {
            $request = Http::getFacadeRoot()
                ->withOptions($this->config['client_options'] ?? [])
                ->timeout($timeout)
                ->accept('application/json');
            $options = [];
            if ($json !== '') {
                $request = $request->withBody($json, 'application/json');
                $options['body'] = $json;
            }
            $response = $request->send($method, $url, $options);

            return [$response->status(), $response->body()];
        }

        if ($this->http === null) {
            $this->http = new GuzzleClient($this->config['client_options'] ?? []);
        }
        $options = ['headers' => ['Accept' => 'application/json'], 'http_errors' => false, 'timeout' => $timeout];
        if ($json !== '') {
            $options['body'] = $json;
            $options['headers']['Content-Type'] = 'application/json';
        }
        $response = $this->http->request($method, $url, $options);

        return [$response->getStatusCode(), (string) $response->getBody()];
    }

    /** @return list<string> */
    protected static function ids($userIds): array
    {
        $ids = [];
        foreach ($userIds as $id) {
            $ids[] = (string) $id;
        }

        return array_values(array_unique($ids));
    }

    protected static function segment(string $id): string
    {
        if ($id === '') {
            throw new \InvalidArgumentException('An ID is required.');
        }

        return rawurlencode($id);
    }

    protected static function queryString(array $params): string
    {
        $pairs = [];
        foreach ($params as $key => $value) {
            $pairs[] = $key.'='.$value;
        }

        return implode('&', $pairs);
    }

    protected static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
