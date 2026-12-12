<?php

namespace Hibira\Laravel\Chat\Local\Models;

use Illuminate\Database\Eloquent\Model;

class Moderation extends Model
{
    use UsesChatTables;

    public const CHAT_TABLE = 'moderations';

    public $timestamps = true;

    protected $guarded = [];
}
