<?php

namespace App\Support\Observability;

use App\Models\AdminUser;
use App\Models\User;
use Illuminate\Auth\Events\Authenticated;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Sentry\State\Scope;
use Sentry\UserDataBag;

use function Sentry\configureScope;

/**
 * Names the signed-in account on Sentry events by ulid, or staff:{id} with the
 * role, and nothing else (decision 0010, Q7). Staff ids are numeric and would
 * collide with app users' ids, hence the prefix.
 */
class IdentifySentryUser
{
    public function handle(Authenticated|TokenAuthenticated $event): void
    {
        $account = $event instanceof TokenAuthenticated ? $event->token->tokenable : $event->user;

        $user = match (true) {
            $account instanceof User => new UserDataBag($account->ulid),
            $account instanceof AdminUser => UserDataBag::createFromArray(['id' => "staff:{$account->id}", 'role' => $account->role->value]),
            default => null,
        };

        if ($user !== null) {
            configureScope(fn (Scope $scope) => $scope->setUser($user));
        }
    }
}
