<?php

namespace Hibira\Laravel\Chat\Local;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Maps your users to chat user IDs (strings, so integer, UUID, ULID and
 * string keys all work) and names. Bind your own implementation, or set
 * hibira.chat.local.identity to its class.
 */
interface IdentityResolver
{
    /** The chat user ID of a signed-in user. */
    public function id(Authenticatable $user): string;

    /** Whether a chat user ID belongs to a user of the app (for adding members). */
    public function exists(string $id): bool;

    /**
     * Display data for some chat user IDs.
     *
     * @param  string[]  $ids
     * @return array<string, array{name?: string, avatar_url?: string|null}>
     */
    public function profiles(array $ids): array;
}
