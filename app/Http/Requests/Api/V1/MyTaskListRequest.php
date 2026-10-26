<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\TaskStatus;
use App\Http\Requests\Api\V1\Concerns\HasQueryParameters;
use App\Http\Requests\Api\V1\Concerns\PagesTaskLists;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filters of /me/tasks and /me/jobs. status is a group, not a raw task status.
 */
class MyTaskListRequest extends FormRequest
{
    use HasQueryParameters;
    use PagesTaskLists;

    /**
     * @var array<string, list<TaskStatus>>
     */
    private const GROUPS = [
        'open' => [TaskStatus::Open],
        'active' => [TaskStatus::Assigned, TaskStatus::InProgress, TaskStatus::ProofSubmitted, TaskStatus::Disputed],
        'completed' => [TaskStatus::Completed],
        'cancelled' => [TaskStatus::Cancelled],
    ];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $groups = array_keys(self::GROUPS);

        if ($this->routeIs('api.v1.me.jobs.index')) {
            $groups = array_values(array_diff($groups, ['open']));
        }

        return [
            'status' => ['nullable', Rule::in($groups)],
        ] + $this->pagingRules();
    }

    /**
     * @return list<TaskStatus>|null null for every status
     */
    public function statuses(): ?array
    {
        $group = $this->validated('status');

        return $group === null ? null : self::GROUPS[$group];
    }
}
