<?php

namespace Hibira\Laravel\Chat\Local\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A file in the app's own storage disk. Downloaded only through the chat
 * routes, by members of its conversation.
 */
class Attachment extends Model
{
    use HasUlids, UsesChatTables;

    public const CHAT_TABLE = 'attachments';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = ['size' => 'integer', 'created_at' => 'datetime'];
}
