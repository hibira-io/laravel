<?php

namespace Hibira\Laravel\Chat\Local;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * The default identity resolver: the user model of the default auth guard's
 * provider (or hibira.chat.local.user_model), its primary key as the chat
 * user ID and its `name` column (hibira.chat.local.name_column).
 */
class EloquentIdentityResolver implements IdentityResolver
{
    /** @var class-string<Model>|null */
    protected $model;

    protected $nameColumn;

    public function __construct(?string $model = null, ?string $nameColumn = 'name')
    {
        $this->model = $model;
        $this->nameColumn = $nameColumn;
    }

    public function id(Authenticatable $user): string
    {
        return (string) $user->getAuthIdentifier();
    }

    public function exists(string $id): bool
    {
        $model = $this->model();

        return $model !== null && $model::query()->whereKey($id)->exists();
    }

    public function profiles(array $ids): array
    {
        $model = $this->model();
        if ($model === null || $ids === [] || $this->nameColumn === null) {
            return [];
        }
        $instance = new $model;
        $out = [];
        foreach ($model::query()->whereKey(array_values(array_unique($ids)))->get([$instance->getKeyName(), $this->nameColumn]) as $user) {
            $out[(string) $user->getKey()] = ['name' => (string) $user->getAttribute($this->nameColumn)];
        }

        return $out;
    }

    /** @return class-string<Model>|null */
    protected function model(): ?string
    {
        if ($this->model) {
            return $this->model;
        }
        // Token guards such as Sanctum have no provider of their own: fall
        // back to the web guard's, then the "users" provider.
        foreach ([config('auth.defaults.guard'), 'web'] as $guard) {
            $provider = config("auth.guards.$guard.provider");
            if ($provider && ($model = config("auth.providers.$provider.model"))) {
                return $model;
            }
        }

        return config('auth.providers.users.model');
    }
}
