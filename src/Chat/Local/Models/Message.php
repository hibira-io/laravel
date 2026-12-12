<?php

namespace Hibira\Laravel\Chat\Local\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $conversation_id
 * @property int $seq
 * @property int $rev
 * @property string|null $sender_id
 * @property string $kind text|system
 * @property string $text
 * @property array|null $metadata
 * @property int|null $reply_to_seq
 * @property string|null $client_id
 */
class Message extends Model
{
    use HasUlids, UsesChatTables;

    public const CHAT_TABLE = 'messages';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = [
        'seq' => 'integer',
        'rev' => 'integer',
        'reply_to_seq' => 'integer',
        'metadata' => 'array',
        'forwarded_from' => 'array',
        'created_at' => 'datetime',
        'edited_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'conversation_id');
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(Reaction::class, 'message_id')->orderBy('id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class, 'message_id');
    }

    public function mentions(): HasMany
    {
        return $this->hasMany(Mention::class, 'message_id');
    }
}
