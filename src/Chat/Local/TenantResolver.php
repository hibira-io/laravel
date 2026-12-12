<?php

namespace Hibira\Laravel\Chat\Local;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Multi-tenant apps: the tenant a user is acting in. Every chat query is
 * scoped by it, so a conversation of another tenant is a 404. Set
 * hibira.chat.local.tenant to your class; without one, there are no tenants.
 */
interface TenantResolver
{
    public function tenant(Authenticatable $user): ?string;
}
