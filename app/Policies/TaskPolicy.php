<?php

namespace App\Policies;

use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Who may see or act on a task. A task the viewer may not see answers 404,
 * never 403, so its existence is not revealed (decision 0004 #10).
 */
class TaskPolicy
{
    public function view(User $user, Task $task): Response
    {
        $visible = in_array($user->id, [$task->poster_id, $task->worker_id], true)
            || ($task->status === TaskStatus::Open && $task->moderation === TaskModeration::Clean);

        return $visible ? Response::allow() : Response::denyAsNotFound();
    }

    public function addPhoto(User $user, Task $task): Response
    {
        return $this->posterOnly($user, $task);
    }

    private function posterOnly(User $user, Task $task): Response
    {
        $view = $this->view($user, $task);

        if ($view->denied()) {
            return $view;
        }

        return $user->id === $task->poster_id ? Response::allow() : Response::deny();
    }
}
