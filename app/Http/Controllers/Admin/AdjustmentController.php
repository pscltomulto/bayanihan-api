<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AdjustmentRequestStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ModerationReasonRequest;
use App\Http\Requests\Admin\StoreAdjustmentRequest;
use App\Models\AdjustmentRequest;
use App\Models\AdminUser;
use App\Models\User;
use App\Services\Admin\AdjustmentService;
use App\Services\Admin\AdminGate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Point adjustments: the pending and decided requests, the request form and
 * the second staff member's approve or reject (decision 0008, Q17).
 */
class AdjustmentController extends Controller
{
    private const DONE = 50;

    private const MATCHES = 10;

    public function index(Request $request, AdjustmentService $service): Response
    {
        $staff = $this->staff($request);
        $pending = AdjustmentRequest::query()
            ->with(['user.wallet', 'requester:id,name', 'decider:id,name'])
            ->where('status', AdjustmentRequestStatus::Pending)
            ->where('expires_at', '>', now())
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
        $done = AdjustmentRequest::query()
            ->with(['user.wallet', 'requester:id,name', 'decider:id,name'])
            ->where(fn (Builder $query) => $query->where('status', '!=', AdjustmentRequestStatus::Pending)->orWhere('expires_at', '<=', now()))
            ->orderByDesc('id')
            ->limit(self::DONE)
            ->get();

        return Inertia::render('Admin/Adjustments/Index', [
            'pending' => $pending->map(fn (AdjustmentRequest $row) => $this->row($row, $staff, $service))->values()->all(),
            'done' => $done->map(fn (AdjustmentRequest $row) => $this->row($row, $staff, $service))->values()->all(),
            'approval_over' => $service->approvalOver(),
        ]);
    }

    public function create(Request $request, AdjustmentService $service, AdminGate $gate): Response
    {
        $staff = $this->staff($request);
        $user = $request->filled('user') ? $this->user($request->string('user')->toString())->load('wallet') : null;
        $search = trim($request->string('q')->toString());

        return Inertia::render('Admin/Adjustments/Create', [
            'user' => $user === null ? null : [
                'ulid' => $user->ulid,
                'display_name' => $user->display_name,
                'available' => $user->wallet->available ?? 0,
                'own_account' => $gate->isSelf($staff, $user),
                'second_approver' => $service->hasOtherApprover($staff, $user),
                'staff_linked' => $service->linkedToStaff($user),
                'recent_total' => $service->recentTotal($staff, $user),
            ],
            'q' => $search,
            'matches' => $user === null && $search !== '' ? $this->matches($search) : [],
            'approval_over' => $service->approvalOver(),
            'idempotency_key' => 'adj-'.strtolower((string) Str::ulid()),
        ]);
    }

    public function store(StoreAdjustmentRequest $request, AdjustmentService $service): RedirectResponse
    {
        $pending = $service->request(
            $this->staff($request),
            $this->user($request->string('user')->toString()),
            $request->integer('amount'),
            $request->string('reason')->toString(),
            $request->string('idempotency_key')->toString(),
        );

        return redirect()->route('admin.adjustments.index')->with('flash.success', match ($pending?->displayStatus()) {
            null => 'Adjustment posted to the ledger.',
            AdjustmentRequestStatus::Pending => 'Adjustment sent for a second approval. It expires if nobody decides it in time.',
            AdjustmentRequestStatus::Executed => 'This adjustment was already approved and posted to the ledger.',
            AdjustmentRequestStatus::Rejected => 'This adjustment request was already rejected. No points moved.',
            AdjustmentRequestStatus::Expired => 'This adjustment request expired without a decision. No points moved.',
        });
    }

    public function approve(Request $request, string $adjustment, AdjustmentService $service): RedirectResponse
    {
        $service->approve($this->staff($request), $this->adjustment($adjustment));

        return redirect()->back()->with('flash.success', 'Adjustment approved and posted to the ledger.');
    }

    public function reject(ModerationReasonRequest $request, string $adjustment, AdjustmentService $service): RedirectResponse
    {
        $service->reject($this->staff($request), $this->adjustment($adjustment), $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', 'Adjustment request rejected. No points moved.');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(AdjustmentRequest $row, AdminUser $staff, AdjustmentService $service): array
    {
        /** @var User $user */
        $user = $row->user;

        return [
            'ulid' => $row->ulid,
            'status' => $row->displayStatus()->value,
            'amount' => $row->amount,
            'reason' => $row->reason,
            'user' => ['ulid' => $user->ulid, 'display_name' => $user->display_name, 'available' => $user->wallet->available ?? 0],
            'requested_by' => $row->requester?->name,
            'own_request' => $row->requested_by === $staff->id,
            'decided_by' => $row->decider?->name,
            'created_at' => $row->created_at?->toIso8601ZuluString(),
            'expires_at' => $row->expires_at->toIso8601ZuluString(),
            'decided_at' => $row->decided_at?->toIso8601ZuluString(),
            'can_approve' => $service->canApprove($staff, $row, $user),
            'can_reject' => $service->canDecide($staff, $row, $user),
        ];
    }

    /**
     * @return list<array{ulid: string, display_name: string|null}>
     */
    private function matches(string $search): array
    {
        return User::query()
            ->where('phone', '!=', config('bayanihan.platform_user_phone'))
            ->where(fn (Builder $query) => Str::isUlid($search)
                ? $query->where('ulid', strtolower($search))
                : $query->where('display_name', 'like', '%'.addcslashes($search, '%_\\').'%'))
            ->orderBy('display_name')
            ->limit(self::MATCHES)
            ->get(['ulid', 'display_name'])
            ->map(fn (User $user) => ['ulid' => $user->ulid, 'display_name' => $user->display_name])
            ->values()
            ->all();
    }

    private function staff(Request $request): AdminUser
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');

        return $staff;
    }

    private function user(string $ulid): User
    {
        return User::query()
            ->where('ulid', strtolower($ulid))
            ->where('phone', '!=', config('bayanihan.platform_user_phone'))
            ->firstOrFail();
    }

    private function adjustment(string $ulid): AdjustmentRequest
    {
        return AdjustmentRequest::query()->where('ulid', strtolower($ulid))->firstOrFail();
    }
}
