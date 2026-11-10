<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AdminAbility;
use App\Enums\TaskPhotoKind;
use App\Enums\TaskStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ModerationReasonRequest;
use App\Http\Resources\Admin\TaskLocationResource;
use App\Models\AdminUser;
use App\Models\Application;
use App\Models\Dispute;
use App\Models\LedgerEntry;
use App\Models\Report;
use App\Models\Task;
use App\Models\TaskPhoto;
use App\Models\User;
use App\Services\Admin\AdminGate;
use App\Services\Admin\AdminLogger;
use App\Services\TaskService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class TaskController extends Controller
{
    private const APPLICATIONS = 100;

    public function show(Request $request, string $task, AdminGate $gate, AdminLogger $logger): Response
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');
        $model = Task::withTrashed()
            ->where('ulid', strtolower($task))
            ->with([
                'poster' => fn ($query) => $query->withTrashed()->with('stats'),
                'worker' => fn ($query) => $query->withTrashed()->with('stats'),
                'category', 'barangay', 'location',
            ])
            ->firstOrFail();
        $ownAccount = $gate->isSelf($staff, $model);
        $ownChat = $gate->isInChat($staff, $model);
        $dispute = Dispute::query()->where('task_id', $model->id)->latest('id')->first();

        $props = [
            'task' => $this->task($model, $dispute, $ownAccount),
            'poster' => $this->person($model->poster),
            'worker' => $this->person($model->worker),
            'applications' => $ownAccount ? [] : $this->applications($model),
            'photos' => $ownAccount ? [] : $this->photos($model),
            'dispute' => $dispute === null ? null : [
                'ulid' => $dispute->ulid,
                'status' => $dispute->status->value,
                'outcome' => $dispute->outcome?->value,
                'opened_at' => $dispute->created_at?->toIso8601ZuluString(),
                'resolved_at' => $dispute->resolved_at?->toIso8601ZuluString(),
            ],
            'reports' => $this->reports($model),
            'checkin' => $model->location === null ? null : [
                'start_distance_m' => $model->location->start_distance_m,
                'proof_distance_m' => $model->location->proof_distance_m,
            ],
            'chat_open' => ! $ownChat && $gate->chatOpen($model),
            'own_chat' => $ownChat,
            'can_remove' => ! $ownAccount
                && $model->status === TaskStatus::Open
                && $model->deleted_at === null
                && $gate->allows($staff, AdminAbility::TasksRemove),
            'own_account' => $ownAccount,
        ];

        if ($gate->seesExactPin($staff, $model)) {
            $props['location'] = $model->location === null ? null : (new TaskLocationResource($model->location))->resolve($request);

            if ($model->location !== null) {
                $logger->view($staff, $model, 'Opened the task page with the exact pin');
            }
        }

        if ($gate->allows($staff, AdminAbility::MoneyView)) {
            $props['ledger'] = $this->ledger($model);
        }

        return Inertia::render('Admin/Tasks/Show', $props);
    }

    public function remove(ModerationReasonRequest $request, Task $task, TaskService $service): RedirectResponse
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');

        $service->adminRemove($task, $staff, $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', 'Task removed. The poster got all the points back.');
    }

    /**
     * @return array<string, mixed>
     */
    private function task(Task $task, ?Dispute $dispute, bool $ownAccount): array
    {
        return [
            'ulid' => $task->ulid,
            'title' => $task->title,
            'description' => $task->description,
            'category' => $task->category?->label_en,
            'barangay' => $task->barangay?->name,
            'points' => $task->points,
            'fee' => $task->fee,
            'status' => $task->status->value,
            'moderation' => $task->moderation->value,
            'removed' => $task->deleted_at !== null,
            'cancel_reason' => $task->cancel_reason?->value,
            'completed_by' => $task->completed_by?->value,
            'applicant_count' => $task->applicant_count,
            'reopen_count' => $task->reopen_count,
            'report_count' => $task->report_count,
            'checkin_flag' => $task->checkin_flag,
            'proof_note' => $ownAccount ? null : $task->proof_note,
            'deadline_at' => $task->deadline_at->toIso8601ZuluString(),
            'auto_release_at' => $task->auto_release_at?->toIso8601ZuluString(),
            'timeline' => array_filter([
                'posted' => $task->created_at?->toIso8601ZuluString(),
                'accepted' => $task->accepted_at?->toIso8601ZuluString(),
                'started' => $task->started_at?->toIso8601ZuluString(),
                'proof_submitted' => $task->proof_submitted_at?->toIso8601ZuluString(),
                'disputed' => $dispute?->created_at?->toIso8601ZuluString(),
                'completed' => $task->completed_at?->toIso8601ZuluString(),
                'cancelled' => $task->cancelled_at?->toIso8601ZuluString(),
                'removed' => $task->deleted_at?->toIso8601ZuluString(),
            ]),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function person(?User $user): ?array
    {
        return $user === null ? null : [
            'ulid' => $user->ulid,
            'display_name' => $user->display_name,
            'status' => $user->status->value,
            'tier' => $user->tier->value,
            'standing' => $user->stats?->standing,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function applications(Task $task): array
    {
        return Application::query()
            ->where('task_id', $task->id)
            ->with(['worker' => fn ($query) => $query->withTrashed()])
            ->orderBy('id')
            ->limit(self::APPLICATIONS)
            ->get()
            ->map(fn (Application $application) => [
                'ulid' => $application->ulid,
                'worker' => $this->person($application->worker),
                'status' => $application->status->value,
                'shortlisted' => $application->shortlisted,
                'note' => $application->note,
                'created_at' => $application->created_at?->toIso8601ZuluString(),
            ])
            ->values()
            ->all();
    }

    /**
     * The poster's task photos are public; start and proof photos stream
     * through the console with no-store.
     *
     * @return list<array{kind: string, url: string}>
     */
    private function photos(Task $task): array
    {
        return TaskPhoto::query()
            ->where('task_id', $task->id)
            ->orderBy('kind')
            ->orderBy('sort')
            ->get(['kind', 'sort', 'path'])
            ->map(fn (TaskPhoto $photo) => [
                'kind' => $photo->kind->value,
                'url' => $photo->kind === TaskPhotoKind::Task
                    ? Storage::disk('public')->url($photo->path)
                    : "/admin/tasks/{$task->ulid}/photos/{$photo->kind->value}-{$photo->sort}",
            ])
            ->values()
            ->all();
    }

    /**
     * Report details stay on the report page.
     *
     * @return list<array<string, mixed>>
     */
    private function reports(Task $task): array
    {
        return Report::query()
            ->where('reportable_type', 'task')
            ->where('reportable_id', $task->id)
            ->orderByDesc('id')
            ->get(['reason', 'status', 'action_taken', 'created_at'])
            ->map(fn (Report $report) => [
                'reason' => $report->reason->value,
                'status' => $report->status->value,
                'action_taken' => $report->action_taken?->value,
                'created_at' => $report->created_at?->toIso8601ZuluString(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ledger(Task $task): array
    {
        $entries = LedgerEntry::query()
            ->whereIn('group_ulid', LedgerEntry::query()->select('group_ulid')->where('task_id', $task->id))
            ->orderBy('id')
            ->get();
        $users = User::withTrashed()->whereKey($entries->pluck('wallet_user_id')->unique())->get(['id', 'ulid', 'display_name', 'phone'])->keyBy('id');
        $platformPhone = config('bayanihan.platform_user_phone');

        return $entries->groupBy('group_ulid')->map(function ($legs, string $group) use ($users, $platformPhone, $task) {
            /** @var LedgerEntry $first */
            $first = $legs->first();

            return [
                'group_ulid' => $group,
                'type' => $first->type->value,
                'created_at' => $first->created_at->toIso8601ZuluString(),
                'legs' => $legs->map(function (LedgerEntry $leg) use ($users, $platformPhone, $task) {
                    $user = $users->get($leg->wallet_user_id);

                    return [
                        'party' => match (true) {
                            $user?->phone === $platformPhone => 'platform',
                            $leg->wallet_user_id === $task->poster_id => 'poster',
                            $leg->wallet_user_id === $task->worker_id => 'worker',
                            default => 'other',
                        },
                        'user' => $user === null || $user->phone === $platformPhone ? null : ['ulid' => $user->ulid, 'display_name' => $user->display_name],
                        'type' => $leg->type->value,
                        'bucket' => $leg->bucket->value,
                        'amount' => $leg->amount,
                    ];
                })->values()->all(),
            ];
        })->values()->all();
    }
}
