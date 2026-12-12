<?php

namespace Hibira\Laravel\Chat\Local\Http;

use Hibira\Laravel\Chat\Local\ChatError;
use Hibira\Laravel\Chat\Local\LocalChat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;

/**
 * The customer-managed chat routes (chat-ui spec/openapi.yaml), as the
 * signed-in user of your own auth guard.
 */
class LocalChatController extends Controller
{
    /** @var LocalChat */
    protected $chat;

    public function __construct(LocalChat $chat)
    {
        $this->chat = $chat;
    }

    protected function actor(Request $request)
    {
        $user = $request->user();
        if ($user === null) {
            throw new ChatError('unauthenticated', 'Sign in first.');
        }

        return $this->chat->actor($user);
    }

    protected function json($data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['X-Hibira-Chat-Spec' => LocalChat::SPEC], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    protected function int(Request $request, string $key, int $default = 0): int
    {
        $v = $request->query($key, $request->input($key));
        if ($v === null || $v === '') {
            return $default;
        }
        if (! is_numeric($v) || (int) $v < 0) {
            throw new ChatError('invalid', "$key must be a number.", [$key => ['number']]);
        }

        return (int) $v;
    }

    protected function string(Request $request, string $key, bool $required = true): ?string
    {
        $v = $request->input($key);
        if ($v === null && ! $required) {
            return null;
        }
        if (! is_string($v)) {
            throw new ChatError('invalid', "$key is required.", [$key => ['required']]);
        }

        return $v;
    }

    public function me(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $profile = $this->chat->identity()->profiles([$actor->id])[$actor->id] ?? [];

        return $this->json([
            'user' => ['id' => $actor->id] + $profile,
            'user_channel' => $this->chat->userChannel($actor->id),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $archived = $request->query('archived');

        return $this->json($this->chat->conversations(
            $this->actor($request),
            $request->query('cursor'),
            $this->int($request, 'limit', 50),
            $archived === null ? null : filter_var($archived, FILTER_VALIDATE_BOOLEAN)
        ));
    }

    public function store(Request $request): JsonResponse
    {
        $members = $request->input('members');
        if (! is_array($members)) {
            throw new ChatError('invalid', 'members is required.', ['members' => ['array of user IDs']]);
        }
        $metadata = $request->input('metadata');
        [$c, $created] = $this->chat->create($this->actor($request), (string) $request->input('type'), $members, [
            'title' => is_string($request->input('title')) ? mb_substr($request->input('title'), 0, 200) : null,
            'visibility' => $request->input('visibility'),
            'metadata' => is_array($metadata) ? $metadata : null,
        ]);

        return $this->json(['conversation' => $this->chat->show($this->actor($request), $c->id)], $created ? 201 : 200);
    }

    public function show(Request $request, string $conversation): JsonResponse
    {
        return $this->json(['conversation' => $this->chat->show($this->actor($request), $conversation)]);
    }

    public function update(Request $request, string $conversation): JsonResponse
    {
        $fields = [];
        foreach (['title', 'metadata', 'muted_until', 'archived'] as $key) {
            if ($request->exists($key)) {
                $fields[$key] = $request->input($key);
            }
        }

        return $this->json(['conversation' => $this->chat->update($this->actor($request), $conversation, $fields)]);
    }

    public function members(Request $request, string $conversation): JsonResponse
    {
        return $this->json(['members' => $this->chat->members($this->actor($request), $conversation)]);
    }

    public function addMember(Request $request, string $conversation): JsonResponse
    {
        $members = $this->chat->addMember($this->actor($request), $conversation, (string) $this->string($request, 'user_id'), (string) ($request->input('role') ?: 'member'));

        return $this->json(['members' => $members], 201);
    }

    public function removeMember(Request $request, string $conversation, string $user)
    {
        $this->chat->removeMember($this->actor($request), $conversation, $user);

        return new Response('', 204);
    }

    public function messages(Request $request, string $conversation): JsonResponse
    {
        $actor = $this->actor($request);
        $limit = $this->int($request, 'limit', 50);
        if ($request->query('before') !== null) {
            return $this->json($this->chat->history($actor, $conversation, max(1, $this->int($request, 'before', 1)), $limit));
        }

        return $this->json($this->chat->sync($actor, $conversation, $this->int($request, 'after'), $this->int($request, 'since_rev'), $limit));
    }

    public function send(Request $request, string $conversation): JsonResponse
    {
        $text = $request->input('text');
        if (! is_string($text)) {
            throw new ChatError('invalid', 'text is required.', ['text' => ['required']]);
        }
        $metadata = $request->input('metadata');
        [$message, $created] = $this->chat->send($this->actor($request), $conversation, $text, array_filter([
            'client_id' => is_string($request->input('client_id')) ? $request->input('client_id') : null,
            'reply_to' => $request->input('reply_to'),
            'metadata' => is_array($metadata) ? $metadata : null,
            'attachments' => is_array($request->input('attachments')) ? $request->input('attachments') : null,
            'mentions' => is_array($request->input('mentions')) ? $request->input('mentions') : null,
        ], function ($v) {
            return $v !== null;
        }));

        return $this->json(['message' => $message], $created ? 201 : 200);
    }

    public function edit(Request $request, string $conversation, int $seq): JsonResponse
    {
        $metadata = $request->input('metadata');

        return $this->json(['message' => $this->chat->edit($this->actor($request), $conversation, $seq, (string) $this->string($request, 'text'), is_array($metadata) ? $metadata : null)]);
    }

    public function destroy(Request $request, string $conversation, int $seq): JsonResponse
    {
        return $this->json(['message' => $this->chat->delete($this->actor($request), $conversation, $seq)]);
    }

    public function react(Request $request, string $conversation, int $seq): JsonResponse
    {
        $on = $request->isMethod('post');
        $emoji = $on ? $request->input('emoji') : $request->query('emoji', $request->input('emoji'));
        if (! is_string($emoji)) {
            throw new ChatError('invalid', 'emoji is required.', ['emoji' => ['required']]);
        }

        return $this->json(['message' => $this->chat->react($this->actor($request), $conversation, $seq, $emoji, $on)]);
    }

    public function read(Request $request, string $conversation): JsonResponse
    {
        return $this->json($this->chat->read($this->actor($request), $conversation, $this->int($request, 'seq')));
    }

    public function typing(Request $request, string $conversation)
    {
        $this->chat->typing($this->actor($request), $conversation);

        return new Response('', 204);
    }

    public function search(Request $request, string $conversation): JsonResponse
    {
        return $this->json($this->chat->search($this->actor($request), $conversation, (string) $request->query('q', '')));
    }

    public function upload(Request $request, string $conversation): JsonResponse
    {
        $file = $request->file('file');
        if ($file === null || ! $file->isValid()) {
            throw new ChatError('invalid', 'file is required.', ['file' => ['required']]);
        }

        return $this->json(['attachment' => $this->chat->upload($this->actor($request), $conversation, $file)], 201);
    }

    public function download(Request $request, string $attachment)
    {
        $a = $this->chat->attachment($this->actor($request), $attachment);
        $disk = Storage::disk($a->disk);

        return $disk->download($a->path, $a->name, [
            'Content-Type' => $a->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            // Browsers must not render uploaded HTML or SVG as a page on your origin.
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
