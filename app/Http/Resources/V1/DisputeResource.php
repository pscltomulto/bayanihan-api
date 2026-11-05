<?php

namespace App\Http\Resources\V1;

use App\Models\Dispute;
use App\Models\DisputeEvidence;
use App\Models\Task;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

/**
 * A dispute for its two parties: both masked statements and both sides'
 * evidence, each photo behind a 30-minute signed URL. Sides are named
 * poster and worker, never by user id.
 *
 * @property Dispute $resource
 */
class DisputeResource extends JsonResource
{
    public const URL_MINUTES = 30;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $dispute = $this->resource->loadMissing(['task', 'evidence']);
        /** @var Task $task */
        $task = $dispute->task;
        $side = fn (int $userId) => $userId === $task->poster_id ? 'poster' : 'worker';
        $evidence = ['poster' => [], 'worker' => []];

        foreach ($dispute->evidence->sortBy('id') as $item) {
            /** @var DisputeEvidence $item */
            $evidence[$side($item->user_id)][] = [
                'ulid' => $item->ulid,
                'url' => URL::temporarySignedRoute(
                    'api.v1.disputes.evidence.show',
                    now()->addMinutes(self::URL_MINUTES),
                    ['dispute' => $dispute->ulid, 'evidence' => $item->ulid],
                ),
                'created_at' => $item->created_at->toIso8601ZuluString(),
            ];
        }

        return [
            'ulid' => $dispute->ulid,
            'task_ulid' => $task->ulid,
            'reason' => $dispute->reason->value,
            'status' => $dispute->status->value,
            'opened_by' => $side($dispute->opened_by),
            'statements' => ['poster' => $dispute->statement_poster, 'worker' => $dispute->statement_worker],
            'evidence' => $evidence,
            'response_due_at' => $dispute->response_due_at->toIso8601ZuluString(),
            'decision_due_at' => $dispute->decision_due_at->toIso8601ZuluString(),
            'outcome' => $dispute->outcome?->value,
            'worker_share' => $dispute->worker_share,
            'admin_note' => $dispute->admin_note,
            'resolved_at' => $dispute->resolved_at?->toIso8601ZuluString(),
            'created_at' => $dispute->created_at?->toIso8601ZuluString(),
        ];
    }
}
