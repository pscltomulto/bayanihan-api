<?php

namespace App\Policies;

use App\Models\CashIn;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * The owner only; anyone else gets 404, so a cash-in's existence is not revealed.
 */
class CashInPolicy
{
    public function view(User $user, CashIn $cashIn): Response
    {
        return $cashIn->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
