<?php

namespace App\Policies;

use App\Models\Dispute;
use App\Models\Task;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * The task's poster and its current worker only; anyone else gets 404, so a
 * dispute's existence is not revealed. Admins read disputes in Phase 8.
 */
class DisputePolicy
{
    public function view(User $user, Dispute $dispute): Response
    {
        /** @var Task $task */
        $task = $dispute->task;

        return in_array($user->id, [$task->poster_id, $task->worker_id], true) ? Response::allow() : Response::denyAsNotFound();
    }

    public function statement(User $user, Dispute $dispute): Response
    {
        return $this->view($user, $dispute);
    }

    public function evidence(User $user, Dispute $dispute): Response
    {
        return $this->view($user, $dispute);
    }
}
