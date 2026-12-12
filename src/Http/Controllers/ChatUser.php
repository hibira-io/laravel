<?php

namespace Hibira\Laravel\Http\Controllers;

/** The chat ID and name of a signed-in user, with or without HasHibiraChat. */
final class ChatUser
{
    public static function id($user): string
    {
        return method_exists($user, 'hibiraChatId') ? $user->hibiraChatId() : (string) $user->getAuthIdentifier();
    }

    public static function name($user): ?string
    {
        if (method_exists($user, 'hibiraChatName')) {
            return $user->hibiraChatName();
        }
        $name = $user->name ?? null;

        return $name === null ? null : (string) $name;
    }
}
