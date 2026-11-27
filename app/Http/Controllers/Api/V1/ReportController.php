<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreReportRequest;
use App\Http\Resources\V1\ReportResource;
use App\Models\User;
use App\Services\ReportService;
use Illuminate\Http\JsonResponse;

/**
 * @group Reports
 */
class ReportController extends Controller
{
    /**
     * Report something
     *
     * Flag a task, a user, a chat message or a rating for Bayanihan to review.
     * A task: one you can see and did not post. A user: anyone but you. A
     * chat message: one sent to you in a task chat you are part of (not your
     * own, not a system message). A rating: a visible one you did not write.
     * Any other target, or one that does not exist, answers the same 422 on
     * target. Nobody is told, and the details are only for Bayanihan's
     * reviewers; the answer echoes the report without them. Reporting the
     * same thing again answers 200 with your first report. A task with open
     * reports from 3 different ID-verified people leaves the feed until
     * Bayanihan reviews it.
     *
     * @authenticated
     *
     * @bodyParam type string required task, user, chat_message or rating. Example: task
     * @bodyParam target string required The ulid of the task, user, chat message or rating. Example: 01JBF6Q2M8R4T6V8X0Z2B4D6F8
     * @bodyParam reason string required prohibited, scam, harassment, fake, spam, unsafe or other. Example: scam
     * @bodyParam details string Up to 500 characters, for the reviewers only. Example: Pinapabayad muna bago gawin ang trabaho.
     *
     * @response 201 {"data": {"type": "task", "target": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "reason": "scam", "status": "open", "created_at": "2026-11-05T07:00:00Z"}}
     * @response 200 scenario="Reported before" {"data": {"type": "task", "target": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "reason": "scam", "status": "open", "created_at": "2026-11-04T07:00:00Z"}}
     * @response 403 scenario="Suspended" {"message": "This account is suspended.", "code": "ACCOUNT_SUSPENDED", "errors": {}}
     * @response 422 {"message": "The selected target is invalid.", "code": "VALIDATION_FAILED", "errors": {"target": ["The selected target is invalid."]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function store(StoreReportRequest $request, ReportService $reports): JsonResponse
    {
        /** @var User $reporter */
        $reporter = $request->user();
        [$report, $created] = $reports->report($reporter, $request->type(), $request->target(), $request->reason(), $request->details());

        return (new ReportResource($report))->response()->setStatusCode($created ? 201 : 200);
    }
}
