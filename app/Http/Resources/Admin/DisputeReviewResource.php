<?php

namespace App\Http\Resources\Admin;

use App\Enums\DisputeStatus;
use App\Models\Dispute;
use App\Models\DisputeEvidence;
use App\Models\Task;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The dispute under review. Evidence photos are linked through the
 * console's streaming route, never by path or signed URL; sides are named
 * poster and worker.
 *
 * @property Dispute $resource
 */
class DisputeReviewResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $dispute = $this->resource;
        /** @var Task $task */
        $task = $dispute->task;
        $side = fn (int $userId) => $userId === $task->poster_id ? 'poster' : 'worker';

        return [
            'ulid' => $dispute->ulid,
            'status' => $dispute->status->value,
            'reason' => $dispute->reason->value,
            'opened_by' => $side($dispute->opened_by),
            'statement_poster' => $dispute->statement_poster,
            'statement_worker' => $dispute->statement_worker,
            'evidence' => $dispute->evidence->sortBy('id')->map(fn (DisputeEvidence $item) => [
                'ulid' => $item->ulid,
                'side' => $side($item->user_id),
                'url' => "/admin/disputes/{$dispute->ulid}/photos/{$item->ulid}",
                'created_at' => $item->created_at->toIso8601ZuluString(),
            ])->values()->all(),
            'opened_at' => $dispute->created_at?->toIso8601ZuluString(),
            'response_due_at' => $dispute->response_due_at->toIso8601ZuluString(),
            'decision_due_at' => $dispute->decision_due_at->toIso8601ZuluString(),
            'overdue' => $dispute->status !== DisputeStatus::Resolved && $dispute->decision_due_at->isPast(),
            'ready' => $dispute->status === DisputeStatus::Open
                || ($dispute->status === DisputeStatus::AwaitingResponse && ! now()->lessThan($dispute->response_due_at)),
            'outcome' => $dispute->outcome?->value,
            'worker_share' => $dispute->worker_share,
            'admin_note' => $dispute->admin_note,
            'resolved_by' => $dispute->adminUser?->name,
            'resolved_at' => $dispute->resolved_at?->toIso8601ZuluString(),
        ];
    }
}
