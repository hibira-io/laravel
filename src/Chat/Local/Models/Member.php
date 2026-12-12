<?php

namespace Hibira\Laravel\Chat\Local\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $conversation_id
 * @property string $user_id
 * @property string $role owner|admin|member
 * @property int $last_read_seq
 */
class Member extends Model
{
    use UsesChatTables;

    public const CHAT_TABLE = 'conversation_members';

    public const ROLES = ['owner', 'admin', 'member'];

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'last_read_seq' => 'integer',
        'muted_until' => 'datetime',
        'archived_at' => 'datetime',
        'joined_at' => 'datetime',
        'left_at' => 'datetime',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'conversation_id');
    }

    public function canModerate(): bool
    {
        return in_array($this->role, ['owner', 'admin'], true);
    }
}
