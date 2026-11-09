<?php

namespace App\Http\Resources\Admin;

use App\Enums\DisputeStatus;
use App\Models\AdminUser;
use App\Models\Dispute;
use App\Models\Task;
use App\Services\Admin\AdminGate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the dispute queue.
 *
 * @property Dispute $resource
 */
class DisputeQueueItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');
        /** @var Task $task */
        $task = $this->resource->task;
        $resolved = $this->resource->status === DisputeStatus::Resolved;

        return [
            'ulid' => $this->resource->ulid,
            'status' => $this->resource->status->value,
            'reason' => $this->resource->reason->value,
            'outcome' => $this->resource->outcome?->value,
            'task_title' => $task->title,
            'points' => $task->points,
            'opened_at' => $this->resource->created_at?->toIso8601ZuluString(),
            'response_due_at' => $this->resource->response_due_at->toIso8601ZuluString(),
            'decision_due_at' => $this->resource->decision_due_at->toIso8601ZuluString(),
            'resolved_at' => $this->resource->resolved_at?->toIso8601ZuluString(),
            'overdue' => ! $resolved && $this->resource->decision_due_at->isPast(),
            'own_account' => app(AdminGate::class)->isSelf($staff, $task),
        ];
    }
}
