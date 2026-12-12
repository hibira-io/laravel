<?php

namespace Hibira\Laravel\Chat\Local;

use Illuminate\Contracts\Auth\Authenticatable;

/** Who is acting: the signed-in user, their chat user ID and tenant. */
final class Actor
{
    /** @var string */
    public $id;

    /** @var string|null */
    public $tenant;

    /** @var Authenticatable|null */
    public $user;

    public function __construct(string $id, ?string $tenant = null, ?Authenticatable $user = null)
    {
        $this->id = $id;
        $this->tenant = $tenant;
        $this->user = $user;
    }
}
