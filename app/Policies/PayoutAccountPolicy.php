<?php

namespace App\Policies;

use App\Models\PayoutAccount;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * The owner only; anyone else gets 404, so an account's existence is not revealed.
 */
class PayoutAccountPolicy
{
    public function update(User $user, PayoutAccount $account): Response
    {
        return $account->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }

    public function delete(User $user, PayoutAccount $account): Response
    {
        return $this->update($user, $account);
    }
}
