<?php

namespace App\Policies;

use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\TaskReleasedWorker;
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

    /**
     * The exact pin, landmark and address: the poster always, the accepted
     * worker until hidden_at (golden rule 7).
     */
    public function viewExactLocation(User $user, Task $task): bool
    {
        if ($user->id === $task->poster_id) {
            return true;
        }

        if ($task->worker_id === null || $user->id !== $task->worker_id) {
            return false;
        }

        $hiddenAt = $task->location?->hidden_at;

        return $hiddenAt === null || $hiddenAt->isFuture();
    }

    public function cancel(User $user, Task $task): Response
    {
        return $this->posterOnly($user, $task);
    }

    public function addPhoto(User $user, Task $task): Response
    {
        return $this->posterOnly($user, $task);
    }

    public function apply(User $user, Task $task): Response
    {
        $view = $this->view($user, $task);

        if ($view->denied()) {
            return $view;
        }

        return $user->id === $task->poster_id ? Response::deny() : Response::allow();
    }

    public function viewApplications(User $user, Task $task): Response
    {
        return $this->posterOnly($user, $task);
    }

    public function closeApplications(User $user, Task $task): Response
    {
        return $this->posterOnly($user, $task);
    }

    /**
     * The accepted worker, or a worker already released from this task so a
     * retry answers 200 (decision 0005).
     */
    public function withdraw(User $user, Task $task): Response
    {
        if ($user->id === $task->worker_id || TaskReleasedWorker::query()->where('task_id', $task->id)->where('worker_id', $user->id)->exists()) {
            return Response::allow();
        }

        $view = $this->view($user, $task);

        return $view->denied() ? $view : Response::deny();
    }

    /**
     * The task chat: the poster and the current worker; a released worker loses it at once.
     */
    public function chat(User $user, Task $task): Response
    {
        if (in_array($user->id, [$task->poster_id, $task->worker_id], true)) {
            return Response::allow();
        }

        $view = $this->view($user, $task);

        return $view->denied() ? $view : Response::deny();
    }

    public function start(User $user, Task $task): Response
    {
        return $this->workerOnly($user, $task);
    }

    public function submitProof(User $user, Task $task): Response
    {
        return $this->workerOnly($user, $task);
    }

    public function confirm(User $user, Task $task): Response
    {
        return $this->posterOnly($user, $task);
    }

    /**
     * Rating: the poster or the task's worker; the status is checked under the lock.
     */
    public function rate(User $user, Task $task): Response
    {
        return $this->partyOnly($user, $task);
    }

    /**
     * "Report a Problem": the poster only; workers answer a dispute, never open one (decision 0007 Q6).
     */
    public function dispute(User $user, Task $task): Response
    {
        return $this->posterOnly($user, $task);
    }

    /**
     * Asking, accepting, declining or withdrawing a mutual cancel: the poster or the current worker.
     */
    public function cancelRequest(User $user, Task $task): Response
    {
        return $this->partyOnly($user, $task);
    }

    private function partyOnly(User $user, Task $task): Response
    {
        if (in_array($user->id, [$task->poster_id, $task->worker_id], true)) {
            return Response::allow();
        }

        $view = $this->view($user, $task);

        return $view->denied() ? $view : Response::deny();
    }

    private function workerOnly(User $user, Task $task): Response
    {
        if ($task->worker_id !== null && $user->id === $task->worker_id) {
            return Response::allow();
        }

        $view = $this->view($user, $task);

        return $view->denied() ? $view : Response::deny();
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
