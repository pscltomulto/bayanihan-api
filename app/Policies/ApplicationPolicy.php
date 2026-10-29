<?php

namespace App\Policies;

use App\Models\Application;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Only the applicant and the task's poster know an application exists; anyone
 * else gets 404 (decision 0005), and so does everyone once the task is deleted.
 */
class ApplicationPolicy
{
    public function view(User $user, Application $application): Response
    {
        if ($application->task === null) {
            return Response::denyAsNotFound();
        }

        return $this->isWorker($user, $application) || $this->isPoster($user, $application)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function withdraw(User $user, Application $application): Response
    {
        return $this->only($user, $application, $this->isWorker($user, $application));
    }

    public function shortlist(User $user, Application $application): Response
    {
        return $this->only($user, $application, $this->isPoster($user, $application));
    }

    public function accept(User $user, Application $application): Response
    {
        return $this->only($user, $application, $this->isPoster($user, $application));
    }

    public function message(User $user, Application $application): Response
    {
        return $this->view($user, $application);
    }

    private function only(User $user, Application $application, bool $allowed): Response
    {
        $view = $this->view($user, $application);

        if ($view->denied()) {
            return $view;
        }

        return $allowed ? Response::allow() : Response::deny();
    }

    private function isWorker(User $user, Application $application): bool
    {
        return $user->id === $application->worker_id;
    }

    private function isPoster(User $user, Application $application): bool
    {
        return $user->id === $application->task?->poster_id;
    }
}
