<?php

namespace Hibira\Laravel\Chat\Local\Models;

use Illuminate\Database\Eloquent\Model;

class Pin extends Model
{
    use UsesChatTables;

    public const CHAT_TABLE = 'pins';

    public $timestamps = false;

    protected $guarded = [];
}
