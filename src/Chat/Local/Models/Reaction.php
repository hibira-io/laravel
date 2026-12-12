<?php

namespace Hibira\Laravel\Chat\Local\Models;

use Illuminate\Database\Eloquent\Model;

class Reaction extends Model
{
    use UsesChatTables;

    public const CHAT_TABLE = 'reactions';

    public $timestamps = false;

    protected $guarded = [];
}
