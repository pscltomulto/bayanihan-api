<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AdminAbility;
use App\Enums\AdminAction;
use App\Enums\TaskStatus;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ModerationReasonRequest;
use App\Http\Requests\Admin\SuspendUserRequest;
use App\Http\Requests\Admin\UserNoteRequest;
use App\Http\Requests\Admin\WarnUserRequest;
use App\Http\Resources\Admin\UserListItemResource;
use App\Http\Resources\Admin\UserProfileResource;
use App\Models\AdminLog;
use App\Models\AdminUser;
use App\Models\ChatMessage;
use App\Models\Dispute;
use App\Models\Rating;
use App\Models\Report;
use App\Models\Task;
use App\Models\User;
use App\Queries\Admin\DashboardStats;
use App\Services\Admin\AdminGate;
use App\Services\Admin\AdminLogger;
use App\Services\Admin\FraudService;
use App\Services\Admin\UserAdminService;
use App\Services\ConsentService;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The users list (search, filters, cursor pages) and the user page with the
 * staff actions. The platform system user is never listed and answers 404.
 */
class UserController extends Controller
{
    private const PER_PAGE = 50;

    private const RECENT = 20;

    private const IN_FLIGHT = [TaskStatus::Assigned, TaskStatus::InProgress, TaskStatus::ProofSubmitted, TaskStatus::Disputed];

    /** Moderators see no money (decision 0008, Q5), so these log rows stay off their history. */
    private const MONEY_ACTIONS = [
        AdminAction::Refund, AdminAction::Adjustment, AdminAction::AdjustmentRequest, AdminAction::AdjustmentApprove,
        AdminAction::AdjustmentReject, AdminAction::PayoutRetry, AdminAction::PayoutRefund, AdminAction::CashOutFreeze, AdminAction::CashOutUnfreeze,
    ];

    public function index(Request $request): Response
    {
        $search = trim($request->string('q')->toString());
        $status = UserStatus::tryFrom($request->string('status')->toString());
        $tier = $request->filled('tier') ? Tier::tryFrom($request->integer('tier')) : null;
        $lowStanding = $request->boolean('low_standing');

        $page = User::query()
            ->with('stats')
            ->where('phone', '!=', config('bayanihan.platform_user_phone'))
            ->when($search !== '', fn (Builder $query) => $this->search($query, $search))
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->when($tier !== null, fn (Builder $query) => $query->where('tier', $tier))
            ->when($lowStanding, fn (Builder $query) => $query->whereHas('stats', fn (Builder $stats) => $stats->where('standing', '<', DashboardStats::LOW_STANDING)))
            ->orderByDesc('id')
            ->cursorPaginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Admin/Users/Index', [
            'users' => [
                'data' => UserListItemResource::collection($page->items())->resolve($request),
                'prev' => $page->previousPageUrl(),
                'next' => $page->nextPageUrl(),
            ],
            'filters' => [
                'q' => $search,
                'status' => $status?->value,
                'tier' => $tier?->value,
                'low_standing' => $lowStanding,
            ],
        ]);
    }

    public function show(Request $request, string $user, AdminGate $gate, AdminLogger $logger, FraudService $fraud, ConsentService $consents): Response
    {
        $staff = $this->staff($request);
        $model = $this->user($user)->load(['stats', 'barangay', 'wallet']);
        $ownAccount = $gate->isSelf($staff, $model);
        $writable = ! $ownAccount && $model->status !== UserStatus::Closed && $model->deleted_at === null;
        $seesMoney = $gate->allows($staff, AdminAbility::MoneyView);
        $flagged = ChatMessage::query()->where('sender_id', $model->id)->where('flagged', true)->count();
        $fromFlag = $request->query('fraud_flag');
        $fraudFlag = $writable && is_string($fromFlag) && $gate->allows($staff, AdminAbility::UsersSuspend) && $gate->allows($staff, AdminAbility::FraudManage)
            ? $fraud->openFlagFor($model, $fromFlag)
            : null;

        $consent = $consents->latestTermsRecord($model);

        $props = [
            'user' => (new UserProfileResource($model, $flagged))->resolve($request),
            'posted_tasks' => $this->tasks(Task::withTrashed()->where('poster_id', $model->id)),
            'worked_tasks' => $this->tasks(Task::withTrashed()->where('worker_id', $model->id)),
            'in_flight_tasks' => $this->inFlight($model),
            'reports_received' => $this->reports(Report::query()->where('reported_user_id', $model->id)),
            'reports_made' => $this->reports(Report::query()->where('reporter_id', $model->id)),
            'disputes' => $this->disputes($model),
            'notes' => $ownAccount ? [] : $this->logs($model, $seesMoney, notes: true),
            'history' => $ownAccount ? [] : $this->logs($model, $seesMoney, notes: false),
            'own_account' => $ownAccount,
            'consent' => $consent === null ? null : [...$consent, 'accepted_at' => $consent['accepted_at']->toIso8601ZuluString()],
            'fraud_flag' => $fraudFlag?->ulid,
            'can' => [
                'warn' => $writable && $gate->allows($staff, AdminAbility::UsersWarn),
                'suspend' => $writable && $model->status === UserStatus::Active && $gate->allows($staff, AdminAbility::UsersSuspend),
                'reinstate' => $writable && $model->status === UserStatus::Suspended && $gate->allows($staff, AdminAbility::UsersSuspend),
                'reset_tier' => $writable && $model->tier === Tier::IdVerified && $gate->allows($staff, AdminAbility::UsersResetTier),
                'note' => $writable && $gate->allows($staff, AdminAbility::UsersNote),
                'adjust' => ! $ownAccount && $gate->allows($staff, AdminAbility::AdjustmentsRequest),
            ],
        ];

        if ($seesMoney) {
            $props['wallet'] = $model->wallet === null ? null : [
                'available' => $model->wallet->available,
                'locked' => $model->wallet->locked,
                'pending_cash_out' => $model->wallet->pending_cash_out,
                'lifetime_earned' => $model->wallet->lifetime_earned,
                'lifetime_cash_in' => $model->wallet->lifetime_cash_in,
                'cash_out_frozen' => $model->wallet->cash_out_frozen,
            ];
        }

        if (! $ownAccount && $model->legal_name !== null) {
            $logger->view($staff, $model, 'Opened the user page with the legal identity');
        }

        return Inertia::render('Admin/Users/Show', $props);
    }

    public function warn(WarnUserRequest $request, string $user, UserAdminService $service): RedirectResponse
    {
        $service->warn($this->staff($request), $this->user($user), $request->string('message')->toString(), $this->report($request));

        return redirect()->back()->with('flash.success', 'Warning sent to the user.');
    }

    public function suspend(SuspendUserRequest $request, string $user, UserAdminService $service): RedirectResponse
    {
        $service->suspend($this->staff($request), $this->user($user), $request->string('reason')->toString(), $this->report($request), $request->filled('fraud_flag') ? $request->string('fraud_flag')->toString() : null);

        return redirect()->back()->with('flash.success', 'Account suspended. Their open tasks were removed and refunded.');
    }

    public function reinstate(ModerationReasonRequest $request, string $user, UserAdminService $service): RedirectResponse
    {
        $service->reinstate($this->staff($request), $this->user($user), $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', 'Account reinstated.');
    }

    public function resetTier(ModerationReasonRequest $request, string $user, UserAdminService $service): RedirectResponse
    {
        $service->resetTier($this->staff($request), $this->user($user), $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', 'Tier reset to 1. The user can submit a new ID.');
    }

    public function note(UserNoteRequest $request, string $user, UserAdminService $service): RedirectResponse
    {
        $service->addNote($this->staff($request), $this->user($user), $request->string('note')->toString());

        return redirect()->back()->with('flash.success', 'Note added.');
    }

    private function staff(Request $request): AdminUser
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');

        return $staff;
    }

    private function user(string $ulid): User
    {
        return User::withTrashed()
            ->where('ulid', strtolower($ulid))
            ->where('phone', '!=', config('bayanihan.platform_user_phone'))
            ->firstOrFail();
    }

    /**
     * @return array{type: string, ulid: string}|null
     */
    private function report(Request $request): ?array
    {
        return $request->filled('report_type')
            ? ['type' => $request->string('report_type')->toString(), 'ulid' => strtolower($request->string('report_target')->toString())]
            : null;
    }

    /**
     * Part of the display name, a phone as +639… or 09…, or an exact ulid.
     *
     * @param  Builder<User>  $query
     */
    private function search(Builder $query, string $search): void
    {
        $phone = PhoneNumber::normalize($search);

        $query->where(function (Builder $where) use ($search, $phone): void {
            $where->where('display_name', 'like', '%'.addcslashes($search, '%_\\').'%');

            if ($phone !== null) {
                $where->orWhere('phone', $phone);
            }

            if (Str::isUlid($search)) {
                $where->orWhere('ulid', strtolower($search));
            }
        });
    }

    /**
     * @param  Builder<Task>  $query
     * @return list<array<string, mixed>>
     */
    private function tasks(Builder $query): array
    {
        return $query->orderByDesc('id')->limit(self::RECENT)->get()
            ->map(fn (Task $task) => [
                'ulid' => $task->ulid,
                'title' => $task->title,
                'status' => $task->status->value,
                'moderation' => $task->moderation->value,
                'points' => $task->points,
                'removed' => $task->deleted_at !== null,
                'created_at' => $task->created_at?->toIso8601ZuluString(),
            ])
            ->values()
            ->all();
    }

    /**
     * Tasks a suspension leaves as they are (Q11), for the confirm dialog.
     *
     * @return list<array<string, mixed>>
     */
    private function inFlight(User $user): array
    {
        return Task::query()
            ->where(fn (Builder $query) => $query->where('poster_id', $user->id)->orWhere('worker_id', $user->id))
            ->whereIn('status', self::IN_FLIGHT)
            ->orderBy('id')
            ->get()
            ->map(fn (Task $task) => [
                'ulid' => $task->ulid,
                'title' => $task->title,
                'status' => $task->status->value,
                'role' => $task->poster_id === $user->id ? 'poster' : 'worker',
            ])
            ->values()
            ->all();
    }

    /**
     * Report rows without their details: those are shown on the report page only.
     *
     * @param  Builder<Report>  $query
     * @return list<array<string, mixed>>
     */
    private function reports(Builder $query): array
    {
        $reports = $query->orderByDesc('id')->limit(self::RECENT)->get();
        $ulids = $reports->groupBy('reportable_type')->map(function ($group, $type) {
            $ids = $group->pluck('reportable_id')->unique()->all();

            return match ($type) {
                'task' => Task::withTrashed()->whereKey($ids)->pluck('ulid', 'id'),
                'user' => User::withTrashed()->whereKey($ids)->pluck('ulid', 'id'),
                'chat_message' => ChatMessage::query()->whereKey($ids)->pluck('ulid', 'id'),
                default => Rating::query()->whereKey($ids)->pluck('ulid', 'id'),
            };
        });

        return $reports->map(fn (Report $report) => [
            'type' => $report->reportable_type,
            'target_ulid' => $ulids->get($report->reportable_type)?->get($report->reportable_id),
            'reason' => $report->reason->value,
            'status' => $report->status->value,
            'action_taken' => $report->action_taken?->value,
            'created_at' => $report->created_at?->toIso8601ZuluString(),
        ])->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function disputes(User $user): array
    {
        return Dispute::query()
            ->with(['task' => fn ($query) => $query->withTrashed()])
            ->whereHas('task', fn (Builder $query) => $query->withTrashed()->where(fn (Builder $q) => $q->where('poster_id', $user->id)->orWhere('worker_id', $user->id)))
            ->orderByDesc('id')
            ->limit(self::RECENT)
            ->get()
            ->map(fn (Dispute $dispute) => [
                'ulid' => $dispute->ulid,
                'status' => $dispute->status->value,
                'outcome' => $dispute->outcome?->value,
                'task_title' => $dispute->task?->title,
                'role' => $dispute->task?->poster_id === $user->id ? 'poster' : 'worker',
                'opened_at' => $dispute->created_at?->toIso8601ZuluString(),
            ])
            ->values()
            ->all();
    }

    /**
     * Internal notes (Q13) or the rest of the staff actions on this user,
     * newest first; never the staff member's ip.
     *
     * @return list<array<string, mixed>>
     */
    private function logs(User $user, bool $seesMoney, bool $notes): array
    {
        return AdminLog::query()
            ->with('adminUser:id,name')
            ->where('subject_type', $user->getMorphClass())
            ->where('subject_id', $user->id)
            ->when($notes, fn (Builder $query) => $query->where('action', AdminAction::UserNote))
            ->when(! $notes, fn (Builder $query) => $query->whereNotIn('action', [AdminAction::UserNote, AdminAction::SensitiveView]))
            ->when(! $notes && ! $seesMoney, fn (Builder $query) => $query->whereNotIn('action', self::MONEY_ACTIONS))
            ->orderByDesc('id')
            ->limit(self::RECENT * 5)
            ->get()
            ->map(fn (AdminLog $log) => [
                'action' => $log->action->value,
                'staff' => $log->adminUser?->name,
                'role' => $log->role->value,
                'reason' => $log->reason,
                'before' => $notes ? null : $log->before,
                'after' => $notes ? null : $log->after,
                'created_at' => $log->created_at->toIso8601ZuluString(),
            ])
            ->values()
            ->all();
    }
}
