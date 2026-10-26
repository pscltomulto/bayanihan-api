<?php

namespace App\Queries;

use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The viewer's own lists, newest first: tasks they posted (/me/tasks) or
 * tasks where they are the accepted worker (/me/jobs). Soft-deleted tasks
 * are left out.
 */
class MyTasksQuery
{
    public const POSTED = 'me.tasks';

    public const JOBS = 'me.jobs';

    /**
     * @param  self::POSTED|self::JOBS  $list
     * @param  list<TaskStatus>|null  $statuses  null for every status
     */
    public function __construct(
        private readonly User $viewer,
        private readonly string $list,
        private readonly ?array $statuses = null,
    ) {}

    /**
     * @return array{0: Collection<int, Task>, 1: string|null}
     */
    public function page(int $perPage, ?string $cursor): array
    {
        $query = Task::query()
            ->where($this->list === self::POSTED ? 'tasks.poster_id' : 'tasks.worker_id', $this->viewer->id)
            ->when($this->statuses !== null, fn (Builder $q) => $q->whereIn('tasks.status', $this->statuses ?? []))
            ->with(TaskFeedQuery::RELATIONS);

        return PageCursor::newestPage($query, $perPage, $cursor, $this->list, $this->viewer->id);
    }
}
