<?php

namespace App\Policies;

use App\Models\CashOut;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * The owner only; anyone else gets 404, so a cash-out's existence is not revealed.
 */
class CashOutPolicy
{
    public function view(User $user, CashOut $cashOut): Response
    {
        return $cashOut->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
