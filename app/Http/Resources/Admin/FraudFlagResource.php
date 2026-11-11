<?php

namespace App\Http\Resources\Admin;

use App\Models\FraudFlag;
use App\Models\Task;
use App\Models\User;
use App\Services\Admin\FraudService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * An open flag on the fraud queue: each user's display name, status and
 * cash-out freeze, never a phone or legal name.
 *
 * @property FraudFlag $resource
 */
class FraudFlagResource extends JsonResource
{
    /**
     * @param  Collection<int, User>  $users  keyed by id
     * @param  Collection<string, Task>  $tasks  keyed by ulid
     */
    public function __construct(FraudFlag $resource, private readonly bool $ownAccount, private readonly Collection $users, private readonly Collection $tasks)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $flag = $this->resource;
        $due = $flag->created_at?->copy()->addHours(FraudService::TARGET_HOURS);

        return [
            'ulid' => $flag->ulid,
            'kind' => $flag->kind->value,
            'status' => $flag->status->value,
            'count' => (int) ($flag->details['count'] ?? 0),
            'created_at' => $flag->created_at?->toIso8601ZuluString(),
            'due_at' => $due?->toIso8601ZuluString(),
            'overdue' => $due !== null && $due->isPast(),
            'own_account' => $this->ownAccount,
            'users' => collect($flag->userIds())
                ->map(fn (int $id) => $this->users->get($id))
                ->filter()
                ->map(fn (User $user) => [
                    'ulid' => $user->ulid,
                    'display_name' => $user->display_name,
                    'status' => $user->trashed() ? 'deleted' : $user->status->value,
                    'cash_out_frozen' => (bool) $user->wallet?->cash_out_frozen,
                ])
                ->values()
                ->all(),
            'tasks' => collect($flag->details['task_ulids'] ?? [])
                ->map(fn (string $ulid) => $this->tasks->get($ulid))
                ->filter()
                ->map(fn (Task $task) => [
                    'ulid' => $task->ulid,
                    'title' => $task->title,
                    'status' => $task->status->value,
                    'poster_ulid' => $this->users->get($task->poster_id)?->ulid,
                    'completed_at' => $task->completed_at?->toIso8601ZuluString(),
                ])
                ->values()
                ->all(),
        ];
    }
}
