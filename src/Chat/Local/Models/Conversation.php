<?php

namespace Hibira\Laravel\Chat\Local\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string|null $tenant_id
 * @property string $type
 * @property string|null $title
 * @property string $visibility
 * @property array|null $metadata
 * @property int $last_seq
 * @property int $rev
 */
class Conversation extends Model
{
    use HasUlids, UsesChatTables;

    public const CHAT_TABLE = 'conversations';

    protected $guarded = [];

    protected $casts = [
        'metadata' => 'array',
        'last_seq' => 'integer',
        'rev' => 'integer',
        'last_message_at' => 'datetime',
    ];

    public function members(): HasMany
    {
        return $this->hasMany(Member::class, 'conversation_id');
    }

    public function currentMembers(): HasMany
    {
        return $this->members()->whereNull('left_at');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class, 'conversation_id');
    }
}
