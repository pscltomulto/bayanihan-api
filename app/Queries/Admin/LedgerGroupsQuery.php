<?php

namespace App\Queries\Admin;

use App\Models\AdminUser;
use App\Models\LedgerEntry;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The console ledger page's reads: group ulids newest first, the groups with
 * their legs, and the daily totals.
 */
class LedgerGroupsQuery
{
    /**
     * @return Collection<int, string>
     */
    public function groupUlids(?User $user, ?Task $task, string $before, int $limit): Collection
    {
        return LedgerEntry::query()
            ->when($user !== null, fn (Builder $query) => $query->where('wallet_user_id', $user?->id))
            ->when($task !== null, fn (Builder $query) => $query->where('task_id', $task?->id))
            ->when($before !== '', fn (Builder $query) => $query->where('group_ulid', '<', $before))
            ->distinct()
            ->orderByDesc('group_ulid')
            ->limit($limit)
            ->pluck('group_ulid');
    }

    /**
     * @param  list<string>  $ulids
     * @return list<array<string, mixed>>
     */
    public function groups(array $ulids): array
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
    public function dailyTotals(Carbon $from, Carbon $to): array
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
}
