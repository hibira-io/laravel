<?php

namespace Hibira\Laravel\Chat\Local\Models;

use Illuminate\Database\Eloquent\Model;

class Mention extends Model
{
    use UsesChatTables;

    public const CHAT_TABLE = 'mentions';

    public $timestamps = false;

    protected $guarded = [];
}
