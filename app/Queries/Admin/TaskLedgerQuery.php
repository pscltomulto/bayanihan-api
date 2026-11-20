<?php

namespace App\Queries\Admin;

use App\Models\LedgerEntry;
use App\Models\Task;
use App\Models\User;

/**
 * Every ledger group that touches a task, for the console's task page. Legs
 * are named by party; the platform wallet carries no user.
 */
class TaskLedgerQuery
{
    /**
     * @return list<array<string, mixed>>
     */
    public function groups(Task $task): array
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
