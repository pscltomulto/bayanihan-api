<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AdminAbility;
use App\Enums\AdminAction;
use App\Http\Controllers\Controller;
use App\Models\AdminLog;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\Verification;
use App\Services\Admin\AdminGate;
use App\Services\TaskService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The audit log: newest first, filtered by staff, action, subject and Manila
 * day. Owner and admin see every row; a moderator only their own. The ip
 * column never leaves the server.
 */
class AdminLogController extends Controller
{
    private const PER_PAGE = 50;

    /** Subject types whose table has a ulid column. */
    private const ULID_SUBJECTS = ['user', 'task', 'application', 'chat_message', 'rating', 'dispute', 'dispute_evidence', 'cash_in', 'cash_out'];

    public function index(Request $request, AdminGate $gate): Response
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');
        $seesAll = $gate->allows($staff, AdminAbility::LogsViewAll);

        $staffId = $seesAll && $request->filled('staff') ? $request->integer('staff') : null;
        $action = AdminAction::tryFrom($request->string('action')->toString());
        $subjectType = $request->string('subject_type')->toString();
        $subjectUlid = strtolower($request->string('subject')->toString());
        $from = $this->day($request->string('from')->toString());
        $to = $this->day($request->string('to')->toString());

        $page = AdminLog::query()
            ->with('adminUser:id,name')
            ->when(! $seesAll, fn (Builder $query) => $query->where('admin_user_id', $staff->id))
            ->when($staffId !== null, fn (Builder $query) => $query->where('admin_user_id', $staffId))
            ->when($action !== null, fn (Builder $query) => $query->where('action', $action))
            ->when($subjectType !== '', fn (Builder $query) => $this->subject($query, $subjectType, $subjectUlid))
            ->when($from !== null, fn (Builder $query) => $query->where('created_at', '>=', $from->copy()->startOfDay()->utc()))
            ->when($to !== null, fn (Builder $query) => $query->where('created_at', '<', $to->copy()->addDay()->startOfDay()->utc()))
            ->orderByDesc('id')
            ->cursorPaginate(self::PER_PAGE)
            ->withQueryString();

        /** @var list<AdminLog> $logs */
        $logs = $page->items();
        $ulids = $this->subjectUlids($logs);

        return Inertia::render('Admin/Logs/Index', [
            'logs' => [
                'data' => array_map(fn (AdminLog $log) => [
                    'id' => $log->id,
                    'action' => $log->action->value,
                    'staff' => $log->adminUser?->name,
                    'role' => $log->role->value,
                    'subject_type' => $log->subject_type,
                    'subject_ulid' => $ulids[$log->subject_type][$log->subject_id] ?? null,
                    'before' => $log->before,
                    'after' => $log->after,
                    'reason' => $log->reason,
                    'amount' => $log->amount,
                    'second_approval' => $log->approved_by !== null,
                    'created_at' => $log->created_at->toIso8601ZuluString(),
                ], $logs),
                'prev' => $page->previousPageUrl(),
                'next' => $page->nextPageUrl(),
            ],
            'filters' => [
                'staff' => $staffId,
                'action' => $action?->value,
                'subject_type' => $subjectType === '' ? null : $subjectType,
                'subject' => $subjectUlid === '' ? null : $subjectUlid,
                'from' => $from?->toDateString(),
                'to' => $to?->toDateString(),
            ],
            'options' => [
                'actions' => array_map(fn (AdminAction $case) => $case->value, AdminAction::cases()),
                'subject_types' => [...self::ULID_SUBJECTS, 'verification', 'setting'],
                'staff' => $seesAll ? AdminUser::query()->orderBy('name')->get(['id', 'name'])->map(fn (AdminUser $member) => ['id' => $member->id, 'name' => $member->name])->all() : [],
            ],
            'sees_all' => $seesAll,
        ]);
    }

    private function day(string $value): ?Carbon
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $day = Carbon::createFromFormat('!Y-m-d', $value, TaskService::LOCAL_TIMEZONE);

        return $day instanceof Carbon && $day->toDateString() === $value ? $day : null;
    }

    /**
     * Verification rows are found by their user's ulid, the key every
     * verification URL uses. An unknown type or ulid matches nothing.
     *
     * @param  Builder<AdminLog>  $query
     */
    private function subject(Builder $query, string $type, string $ulid): void
    {
        $query->where('subject_type', $type);

        if ($ulid === '') {
            return;
        }

        $ids = match (true) {
            $type === 'verification' => Verification::query()->whereIn('user_id', User::withTrashed()->where('ulid', $ulid)->select('id'))->pluck('id')->all(),
            in_array($type, self::ULID_SUBJECTS, true) => $this->subjectQuery($type)->where('ulid', $ulid)->pluck('id')->all(),
            default => [],
        };

        $query->whereIn('subject_id', $ids);
    }

    /**
     * @param  list<AdminLog>  $logs
     * @return array<string, array<int, string>>
     */
    private function subjectUlids(array $logs): array
    {
        $ulids = [];

        foreach (collect($logs)->whereNotNull('subject_id')->groupBy('subject_type') as $type => $group) {
            $ids = $group->pluck('subject_id')->unique()->values()->all();

            if ($type === 'verification') {
                /** @var Collection<int, Verification> $verifications */
                $verifications = Verification::query()->with(['user' => fn ($user) => $user->withTrashed()->select(['id', 'ulid'])])->whereKey($ids)->get(['id', 'user_id']);
                $ulids[$type] = $verifications->mapWithKeys(fn (Verification $verification) => [$verification->id => $verification->user?->ulid])->filter()->all();
            } elseif (in_array($type, self::ULID_SUBJECTS, true)) {
                $ulids[$type] = $this->subjectQuery($type)->whereKey($ids)->pluck('ulid', 'id')->all();
            }
        }

        return $ulids;
    }

    /**
     * @return Builder<Model>
     */
    private function subjectQuery(string $type): Builder
    {
        /** @var class-string<Model> $class */
        $class = Relation::getMorphedModel($type);

        return $class::query()->withoutGlobalScope(SoftDeletingScope::class);
    }
}
