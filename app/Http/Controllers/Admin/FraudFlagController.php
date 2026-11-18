<?php

namespace App\Http\Controllers\Admin;

use App\Enums\FraudFlagStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\FreezeCashOutRequest;
use App\Http\Requests\Admin\MarkFraudFlagActionedRequest;
use App\Http\Requests\Admin\ModerationReasonRequest;
use App\Http\Resources\Admin\FraudFlagResource;
use App\Models\AdminUser;
use App\Models\CashIn;
use App\Models\CashOut;
use App\Models\FraudFlag;
use App\Models\Task;
use App\Models\User;
use App\Services\Admin\AdminGate;
use App\Services\Admin\FraudService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class FraudFlagController extends Controller
{
    public function index(Request $request, AdminGate $gate): Response
    {
        $staff = $this->staff($request);
        $flags = FraudFlag::query()
            ->where('status', FraudFlagStatus::Open)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $users = User::withTrashed()
            ->with('wallet:user_id,cash_out_frozen')
            ->whereKey($flags->flatMap(fn (FraudFlag $flag) => $flag->userIds())->unique()->values()->all())
            ->get(['id', 'ulid', 'display_name', 'status', 'deleted_at'])
            ->keyBy('id');
        $tasks = Task::withTrashed()
            ->whereIn('ulid', $flags->flatMap(fn (FraudFlag $flag) => $flag->details['task_ulids'] ?? [])->unique()->values()->all())
            ->get(['id', 'ulid', 'title', 'status', 'poster_id', 'completed_at'])
            ->keyBy('ulid');

        $cashOuts = CashOut::query()
            ->whereIn('ulid', $flags->map(fn (FraudFlag $flag) => $flag->details['cash_out_ulid'] ?? null)->filter()->unique()->values()->all())
            ->get(['id', 'ulid', 'points', 'status', 'held_reason', 'account_number'])
            ->keyBy('ulid');
        $cashIns = CashIn::query()
            ->whereIn('ulid', $flags->flatMap(fn (FraudFlag $flag) => $flag->details['cash_in_ulids'] ?? [])->unique()->values()->all())
            ->get(['id', 'ulid', 'points', 'paid_at'])
            ->keyBy('ulid');

        return Inertia::render('Admin/FraudFlags/Index', [
            'flags' => $flags->map(fn (FraudFlag $flag) => (new FraudFlagResource($flag, $gate->isSelf($staff, $flag), $users, $tasks, $cashOuts, $cashIns))->resolve($request))->values()->all(),
            'target_hours' => FraudService::TARGET_HOURS,
        ]);
    }

    public function clear(ModerationReasonRequest $request, string $flag, FraudService $service): RedirectResponse
    {
        $service->clear($this->staff($request), $this->flag($flag), $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', 'Flag cleared. Nothing else changed for these users.');
    }

    public function action(MarkFraudFlagActionedRequest $request, string $flag, FraudService $service): RedirectResponse
    {
        $service->markActioned($this->staff($request), $this->flag($flag), $this->user($request->string('user')->toString()), $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', 'Flag marked actioned.');
    }

    public function freeze(FreezeCashOutRequest $request, string $user, FraudService $service): RedirectResponse
    {
        $service->freezeCashOut(
            $this->staff($request),
            $this->user($user),
            $request->string('reason')->toString(),
            $request->filled('fraud_flag') ? $request->string('fraud_flag')->toString() : null,
        );

        return redirect()->back()->with('flash.success', 'Cash-out frozen.');
    }

    public function unfreeze(FreezeCashOutRequest $request, string $user, FraudService $service): RedirectResponse
    {
        $service->unfreezeCashOut($this->staff($request), $this->user($user), $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', 'Cash-out unfrozen.');
    }

    private function staff(Request $request): AdminUser
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');

        return $staff;
    }

    private function flag(string $ulid): FraudFlag
    {
        return FraudFlag::query()->where('ulid', strtolower($ulid))->firstOrFail();
    }

    private function user(string $ulid): User
    {
        return User::withTrashed()
            ->where('ulid', strtolower($ulid))
            ->where('phone', '!=', config('bayanihan.platform_user_phone'))
            ->firstOrFail();
    }
}
