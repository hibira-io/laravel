<?php

namespace Hibira\Laravel\Chat\Local\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A hint waiting to go to Hibira, written in the same transaction as the
 * change it announces (transactional outbox). Payloads are hints only.
 */
class OutboxEvent extends Model
{
    use UsesChatTables;

    public const CHAT_TABLE = 'outbox';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = [
        'channels' => 'array',
        'payload' => 'array',
        'attempts' => 'integer',
        'available_at' => 'datetime',
        'claimed_until' => 'datetime',
        'published_at' => 'datetime',
        'dead_at' => 'datetime',
    ];
}
