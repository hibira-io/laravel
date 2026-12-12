<?php

namespace Hibira\Laravel\Chat\Local\Models;

use Illuminate\Database\Eloquent\Model;

class Block extends Model
{
    use UsesChatTables;

    public const CHAT_TABLE = 'blocks';

    public $timestamps = false;

    protected $guarded = [];
}
