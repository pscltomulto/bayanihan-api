<?php

use App\Enums\UserStatus;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('task.{ulid}', function (User $user, string $ulid): bool {
    $task = Task::query()->where('ulid', $ulid)->first(['id', 'poster_id', 'worker_id']);

    return $task !== null
        && $user->status !== UserStatus::Closed
        && in_array($user->id, [$task->poster_id, $task->worker_id], true);
});
