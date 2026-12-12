<?php

namespace Hibira\Laravel\Chat\Local;

use RuntimeException;

/**
 * An error the chat routes answer with the spec's error shape:
 * {"error": {"code": "...", "message": "..."}}.
 */
class ChatError extends RuntimeException
{
    public const STATUS = [
        'invalid' => 422,
        'unauthenticated' => 401,
        'forbidden' => 403,
        'not_found' => 404,
        'conflict' => 409,
        'too_large' => 413,
        'rate_limited' => 429,
    ];

    /** @var string */
    public $errorCode;

    /** @var array|null */
    public $details;

    public function __construct(string $code, string $message, ?array $details = null)
    {
        parent::__construct($message);
        $this->errorCode = $code;
        $this->details = $details;
    }

    public static function notFound(string $what = 'Conversation'): self
    {
        return new self('not_found', "$what not found.");
    }

    public static function forbidden(string $message): self
    {
        return new self('forbidden', $message);
    }

    /**
     * Client errors (404, 403, 422 …) are expected answers, not failures:
     * returning nothing tells Laravel's handler not to log them.
     */
    public function report(): void
    {
    }

    public function status(): int
    {
        return self::STATUS[$this->errorCode] ?? 400;
    }

    public function body(): array
    {
        $error = ['code' => $this->errorCode, 'message' => $this->getMessage()];
        if ($this->details !== null) {
            $error['details'] = $this->details;
        }

        return ['error' => $error];
    }
}
