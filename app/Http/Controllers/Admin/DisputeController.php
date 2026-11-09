<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AdminAbility;
use App\Enums\ChatMessageType;
use App\Enums\DisputeOutcome;
use App\Enums\DisputeStatus;
use App\Enums\TaskPhotoKind;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ResolveDisputeRequest;
use App\Http\Resources\Admin\DisputeQueueItemResource;
use App\Http\Resources\Admin\DisputeReviewResource;
use App\Models\AdminUser;
use App\Models\ChatMessage;
use App\Models\Dispute;
use App\Models\Task;
use App\Models\TaskPhoto;
use App\Services\Admin\AdminGate;
use App\Services\Admin\AdminLogger;
use App\Services\DisputeService;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The dispute queue (unresolved, the one due first on top) and the ruling
 * page with both sides' statements, evidence, work photos and the chat.
 */
class DisputeController extends Controller
{
    private const PER_PAGE = 50;

    private const CHAT_LIMIT = 500;

    private const FILTERS = [
        'awaiting' => [DisputeStatus::AwaitingResponse],
        'open' => [DisputeStatus::Open],
        'resolved' => [DisputeStatus::Resolved],
    ];

    public function index(Request $request): Response
    {
        $filter = $request->string('status')->toString();
        $statuses = self::FILTERS[$filter] ?? [DisputeStatus::AwaitingResponse, DisputeStatus::Open];

        $page = Dispute::query()
            ->whereIn('status', $statuses)
            ->with('task')
            ->orderBy('decision_due_at')
            ->orderBy('id')
            ->cursorPaginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Admin/Disputes/Index', [
            'disputes' => [
                'data' => DisputeQueueItemResource::collection($page->items())->resolve($request),
                'prev' => $page->previousPageUrl(),
                'next' => $page->nextPageUrl(),
            ],
            'filter' => isset(self::FILTERS[$filter]) ? $filter : null,
        ]);
    }

    public function show(Request $request, Dispute $dispute, AdminGate $gate, AdminLogger $logger): Response
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');
        $dispute->load(['task' => fn ($query) => $query->withTrashed()->with(['poster', 'worker', 'category', 'barangay', 'location']), 'evidence', 'adminUser']);
        /** @var Task $task */
        $task = $dispute->task;
        $ownAccount = $gate->isSelf($staff, $task);
        $canResolve = ! $ownAccount && $gate->allows($staff, AdminAbility::DisputesResolve);

        if (! $ownAccount) {
            $logger->view($staff, $dispute, 'Opened the dispute');
        }

        return Inertia::render('Admin/Disputes/Show', [
            'dispute' => (new DisputeReviewResource($dispute, $ownAccount))->resolve($request),
            'task' => $this->taskCard($task, $dispute, $ownAccount),
            'chat' => $ownAccount ? null : $this->chat($task, $dispute),
            'can_resolve' => $canResolve,
            'own_account' => $ownAccount,
            'outcomes' => array_map(fn (DisputeOutcome $outcome) => $outcome->value, DisputeOutcome::cases()),
            'split_fee' => $canResolve ? ['rate_percent' => (int) Settings::get('fees.rate_percent'), 'min' => (int) Settings::get('fees.min')] : null,
        ]);
    }

    public function resolve(ResolveDisputeRequest $request, Dispute $dispute, DisputeService $service): RedirectResponse
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');
        $outcome = $request->enum('outcome', DisputeOutcome::class) ?? abort(422);
        $share = $request->filled('worker_share') ? $request->integer('worker_share') : null;
        $internal = $request->filled('internal_reason') ? $request->string('internal_reason')->toString() : null;

        $service->resolve($staff, $dispute, $outcome, $share, $request->string('note')->toString(), $internal);

        return redirect()->back()->with('flash.success', 'Dispute resolved. Both sides have been told.');
    }

    /**
     * @return array<string, mixed>
     */
    private function taskCard(Task $task, Dispute $dispute, bool $ownAccount): array
    {
        $person = fn ($user) => $user === null ? null : ['ulid' => $user->ulid, 'display_name' => $user->display_name];
        $photos = $ownAccount ? collect() : TaskPhoto::query()
            ->where('task_id', $task->id)
            ->whereIn('kind', [TaskPhotoKind::Before, TaskPhotoKind::Proof])
            ->orderBy('kind')
            ->orderBy('sort')
            ->get(['kind', 'sort']);

        return [
            'ulid' => $task->ulid,
            'title' => $task->title,
            'description' => $task->description,
            'category' => $task->category?->label_en,
            'barangay' => $task->barangay?->name,
            'points' => $task->points,
            'fee' => $task->fee,
            'status' => $task->status->value,
            'cancel_reason' => $task->cancel_reason?->value,
            'completed_by' => $task->completed_by?->value,
            'poster' => $person($task->poster),
            'worker' => $person($task->worker),
            'proof_note' => $ownAccount ? null : $task->proof_note,
            'checkin' => [
                'start_distance_m' => $task->location?->start_distance_m,
                'proof_distance_m' => $task->location?->proof_distance_m,
                'flagged' => $task->checkin_flag,
            ],
            'photos' => $photos->map(fn (TaskPhoto $photo) => [
                'kind' => $photo->kind->value,
                'url' => "/admin/disputes/{$dispute->ulid}/photos/{$photo->kind->value}-{$photo->sort}",
            ])->values()->all(),
            'timeline' => array_filter([
                'posted' => $task->created_at?->toIso8601ZuluString(),
                'accepted' => $task->accepted_at?->toIso8601ZuluString(),
                'started' => $task->started_at?->toIso8601ZuluString(),
                'proof_submitted' => $task->proof_submitted_at?->toIso8601ZuluString(),
                'disputed' => $dispute->created_at?->toIso8601ZuluString(),
                'completed' => $task->completed_at?->toIso8601ZuluString(),
                'cancelled' => $task->cancelled_at?->toIso8601ZuluString(),
            ]),
        ];
    }

    /**
     * @return list<array<string, mixed>>|null null once the chat is no longer open to staff
     */
    private function chat(Task $task, Dispute $dispute): ?array
    {
        if ($dispute->resolved_at !== null && $dispute->resolved_at->lt(now()->subDays(AdminGate::CHAT_DAYS_AFTER_RULING))) {
            return null;
        }

        if ($task->worker_id === null) {
            return [];
        }

        return ChatMessage::query()
            ->where('task_id', $task->id)
            ->where('worker_id', $task->worker_id)
            ->orderByDesc('id')
            ->limit(self::CHAT_LIMIT)
            ->get(['ulid', 'sender_id', 'type', 'body', 'flagged', 'created_at'])
            ->reverse()
            ->map(fn (ChatMessage $message) => [
                'ulid' => $message->ulid,
                'side' => match (true) {
                    $message->sender_id === null => 'system',
                    $message->sender_id === $task->poster_id => 'poster',
                    default => 'worker',
                },
                'body' => $message->type === ChatMessageType::Image ? null : $message->body,
                'image' => $message->type === ChatMessageType::Image,
                'flagged' => $message->flagged,
                'created_at' => $message->created_at->toIso8601ZuluString(),
            ])
            ->values()
            ->all();
    }
}
