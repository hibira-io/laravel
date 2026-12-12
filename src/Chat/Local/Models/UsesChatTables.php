<?php

namespace Hibira\Laravel\Chat\Local\Models;

/**
 * The chat tables live on the connection and under the prefix set in
 * config/hibira.php (chat.local.connection, chat.local.table_prefix).
 */
trait UsesChatTables
{
    public function getConnectionName()
    {
        return config('hibira.chat.local.connection') ?: parent::getConnectionName();
    }

    public function getTable()
    {
        return (config('hibira.chat.local.table_prefix') ?? 'chat_').static::CHAT_TABLE;
    }
}
