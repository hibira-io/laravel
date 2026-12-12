<?php

namespace Hibira\Laravel\Tests\Fixtures;

use Illuminate\Foundation\Auth\User;

class ChatUser extends User
{
    protected $table = 'users';

    protected $guarded = [];

    public $timestamps = false;
}
