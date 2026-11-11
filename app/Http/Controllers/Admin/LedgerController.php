<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Models\LedgerEntry;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The read-only ledger (plan task 11): ledger groups with every leg, for one
 * user or one task or the whole ledger, newest first, and, on the whole
 * ledger only, the daily totals per type over a range of Manila days.
 */
class LedgerController extends Controller
{
    private const PER_PAGE = 50;

    private const DEFAULT_DAYS = 7;

    private const MAX_DAYS = 92;

    public function index(Request $request): Response
    {
        $user = $request->filled('user') ? User::withTrashed()->where('ulid', strtolower($request->string('user')->toString()))->firstOrFail() : null;
        $task = $user === null && $request->filled('task') ? Task::withTrashed()->where('ulid', strtolower($request->string('task')->toString()))->firstOrFail() : null;
        $before = $request->string('before')->toString();
        [$from, $to] = $this->range($request);

        $ulids = LedgerEntry::query()
            ->when($user !== null, fn (Builder $query) => $query->where('wallet_user_id', $user?->id))
            ->when($task !== null, fn (Builder $query) => $query->where('task_id', $task?->id))
            ->when($before !== '', fn (Builder $query) => $query->where('group_ulid', '<', $before))
            ->distinct()
            ->orderByDesc('group_ulid')
            ->limit(self::PER_PAGE + 1)
            ->pluck('group_ulid');

        $next = $ulids->count() > self::PER_PAGE ? $ulids->get(self::PER_PAGE - 1) : null;

        return Inertia::render('Admin/Ledger/Index', [
            'groups' => [
                'data' => $this->groups($ulids->take(self::PER_PAGE)->all()),
                'next' => $next === null ? null : $request->fullUrlWithQuery(['before' => $next]),
                'first' => $before === '' ? null : $request->fullUrlWithoutQuery(['before']),
            ],
            'daily_totals' => $user === null && $task === null ? $this->dailyTotals($from, $to) : null,
            'filters' => [
                'user' => $user === null ? null : ['ulid' => $user->ulid, 'display_name' => $user->display_name],
                'task' => $task === null ? null : ['ulid' => $task->ulid, 'title' => $task->title],
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
            ],
        ]);
    }

    /**
     * @param  list<string>  $ulids
     * @return list<array<string, mixed>>
     */
    private function groups(array $ulids): array
    {
        $entries = LedgerEntry::query()->whereIn('group_ulid', $ulids)->orderBy('id')->get();
        $users = User::withTrashed()->whereKey($entries->pluck('wallet_user_id')->unique()->all())->get(['id', 'ulid', 'display_name', 'phone'])->keyBy('id');
        $tasks = Task::withTrashed()->whereKey($entries->pluck('task_id')->filter()->unique()->all())->get(['id', 'ulid', 'title'])->keyBy('id');
        $staff = AdminUser::query()->whereKey($entries->pluck('admin_user_id')->filter()->unique()->all())->pluck('name', 'id');
        $platform = (string) config('bayanihan.platform_user_phone');
        $byGroup = $entries->groupBy('group_ulid');

        return array_values(array_filter(array_map(function (string $ulid) use ($byGroup, $users, $tasks, $staff, $platform): ?array {
            /** @var Collection<int, LedgerEntry>|null $legs */
            $legs = $byGroup->get($ulid);

            if ($legs === null) {
                return null;
            }

            /** @var LedgerEntry $first */
            $first = $legs->first();
            $task = $first->task_id === null ? null : $tasks->get($first->task_id);

            return [
                'group_ulid' => $ulid,
                'created_at' => $first->created_at->toIso8601ZuluString(),
                'sum' => (int) $legs->sum('amount'),
                'task' => $task === null ? null : ['ulid' => $task->ulid, 'title' => $task->title],
                'staff' => $first->admin_user_id === null ? null : $staff->get($first->admin_user_id),
                'reason' => $first->reason,
                'legs' => $legs->map(function (LedgerEntry $leg) use ($users, $platform): array {
                    $owner = $users->get($leg->wallet_user_id);

                    return [
                        'type' => $leg->type->value,
                        'user_ulid' => $owner?->ulid,
                        'user_name' => $owner?->phone === $platform ? 'Platform' : $owner?->display_name,
                        'bucket' => $leg->bucket->value,
                        'amount' => $leg->amount,
                        'balance_after' => $leg->balance_after,
                    ];
                })->values()->all(),
            ];
        }, $ulids)));
    }

    /**
     * Credits and debits per type and Manila day. Manila keeps one offset all
     * year, so a fixed-offset CONVERT_TZ needs no time zone tables.
     *
     * @return list<array{date: string, type: string, credit: int, debit: int}>
     */
    private function dailyTotals(Carbon $from, Carbon $to): array
    {
        $offset = $from->format('P');

        return LedgerEntry::query()
            ->selectRaw("DATE(CONVERT_TZ(created_at, '+00:00', ?)) AS day, type, SUM(CASE WHEN amount > 0 THEN amount ELSE 0 END) AS credit, SUM(CASE WHEN amount < 0 THEN amount ELSE 0 END) AS debit", [$offset])
            ->where('created_at', '>=', $from->copy()->startOfDay()->utc())
            ->where('created_at', '<', $to->copy()->addDay()->startOfDay()->utc())
            ->groupBy('day', 'type')
            ->orderBy('day')
            ->orderBy('type')
            ->toBase()
            ->get()
            ->map(fn (object $row) => [
                'date' => (string) $row->day,
                'type' => (string) $row->type,
                'credit' => (int) $row->credit,
                'debit' => (int) $row->debit,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function range(Request $request): array
    {
        $today = Carbon::now((string) config('app.display_timezone'))->startOfDay();
        $to = $this->day($request->string('to')->toString()) ?? $today;
        $from = $this->day($request->string('from')->toString()) ?? $to->copy()->subDays(self::DEFAULT_DAYS - 1);

        if ($from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
        }

        if ($from->diffInDays($to) >= self::MAX_DAYS) {
            $from = $to->copy()->subDays(self::MAX_DAYS - 1);
        }

        return [$from, $to];
    }

    private function day(string $value): ?Carbon
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $day = Carbon::createFromFormat('!Y-m-d', $value, (string) config('app.display_timezone'));

        return $day instanceof Carbon && $day->toDateString() === $value ? $day : null;
    }
}
