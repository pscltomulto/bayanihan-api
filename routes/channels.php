<?php

use App\Enums\UserStatus;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('task.{ulid}.{workerUlid}', function (User $user, string $ulid, string $workerUlid): bool {
    $task = Task::query()->with(['worker' => fn ($query) => $query->withTrashed()->select('id', 'ulid')])->where('ulid', $ulid)->first(['id', 'poster_id', 'worker_id']);

    return $task !== null
        && $task->worker !== null
        && $task->worker->ulid === $workerUlid
        && $user->status !== UserStatus::Closed
        && in_array($user->id, [$task->poster_id, $task->worker_id], true);
});
