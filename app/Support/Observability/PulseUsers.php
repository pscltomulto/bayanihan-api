<?php

namespace App\Support\Observability;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Laravel\Pulse\Users;

/**
 * Pulse names app users by ulid and tier only (decision 0010, Q10): never a
 * phone, name or email, and no avatar, since the default fetches a Gravatar
 * with an email hash. Staff requests aren't attributed: their ids would be
 * read back as app users' ids.
 */
class PulseUsers extends Users
{
    /** @var EloquentCollection<int, User> */
    private EloquentCollection $users;

    public function __construct()
    {
        $this->users = new EloquentCollection;
    }

    public function key(Authenticatable $user): int|string|null
    {
        return $user instanceof User ? $user->getAuthIdentifier() : null;
    }

    public function load(Collection $keys): self
    {
        $this->users = User::query()->withTrashed()->findMany($keys);

        return $this;
    }

    public function find(int|string|null $key): object
    {
        $user = $this->users->first(fn (User $user) => $user->id == $key);

        return (object) [
            'name' => $user === null ? "user #{$key}" : "user {$user->ulid}",
            'extra' => $user === null ? '' : "tier {$user->tier->value}",
        ];
    }
}
