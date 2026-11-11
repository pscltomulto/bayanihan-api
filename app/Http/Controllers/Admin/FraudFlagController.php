<?php

namespace App\Http\Controllers\Admin;

use App\Enums\FraudFlagStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\FreezeCashOutRequest;
use App\Http\Requests\Admin\MarkFraudFlagActionedRequest;
use App\Http\Requests\Admin\ModerationReasonRequest;
use App\Models\AdminUser;
use App\Models\FraudFlag;
use App\Models\Task;
use App\Models\User;
use App\Services\Admin\AdminGate;
use App\Services\Admin\FraudService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The fraud flags queue (decision 0008, Q19), oldest first against a 48-hour
 * target, and the review actions: clear a flag, freeze or unfreeze a user's
 * cash-out. Owner and admin only (fraud.manage).
 */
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

        return Inertia::render('Admin/FraudFlags/Index', [
            'flags' => $flags->map(function (FraudFlag $flag) use ($staff, $gate, $users, $tasks): array {
                $ownAccount = $gate->isSelf($staff, $flag);

                return [
                    'ulid' => $flag->ulid,
                    'kind' => $flag->kind->value,
                    'status' => $flag->status->value,
                    'count' => (int) ($flag->details['count'] ?? 0),
                    'created_at' => $flag->created_at?->toIso8601ZuluString(),
                    'due_at' => $flag->created_at?->addHours(FraudService::TARGET_HOURS)->toIso8601ZuluString(),
                    'overdue' => $flag->created_at !== null && $flag->created_at->addHours(FraudService::TARGET_HOURS)->isPast(),
                    'own_account' => $ownAccount,
                    'users' => collect($flag->userIds())
                        ->map(fn (int $id) => $users->get($id))
                        ->filter()
                        ->map(fn (User $user) => [
                            'ulid' => $user->ulid,
                            'display_name' => $user->display_name,
                            'status' => $user->trashed() ? 'deleted' : $user->status->value,
                            'cash_out_frozen' => (bool) $user->wallet?->cash_out_frozen,
                        ])
                        ->values()
                        ->all(),
                    'tasks' => collect($flag->details['task_ulids'] ?? [])
                        ->map(fn (string $ulid) => $tasks->get($ulid))
                        ->filter()
                        ->map(fn (Task $task) => [
                            'ulid' => $task->ulid,
                            'title' => $task->title,
                            'status' => $task->status->value,
                            'poster_ulid' => $users->get($task->poster_id)?->ulid,
                            'completed_at' => $task->completed_at?->toIso8601ZuluString(),
                        ])
                        ->values()
                        ->all(),
                ];
            })->values()->all(),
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
