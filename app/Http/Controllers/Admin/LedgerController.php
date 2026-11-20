<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Task;
use App\Models\User;
use App\Queries\Admin\LedgerGroupsQuery;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class LedgerController extends Controller
{
    private const PER_PAGE = 50;

    private const DEFAULT_DAYS = 7;

    private const MAX_DAYS = 92;

    public function index(Request $request, LedgerGroupsQuery $ledger): Response
    {
        $user = $request->filled('user') ? User::withTrashed()->where('ulid', strtolower($request->string('user')->toString()))->firstOrFail() : null;
        $task = $user === null && $request->filled('task') ? Task::withTrashed()->where('ulid', strtolower($request->string('task')->toString()))->firstOrFail() : null;
        $before = $request->string('before')->toString();
        [$from, $to] = $this->range($request);

        $ulids = $ledger->groupUlids($user, $task, $before, self::PER_PAGE + 1);

        $next = $ulids->count() > self::PER_PAGE ? $ulids->get(self::PER_PAGE - 1) : null;

        return Inertia::render('Admin/Ledger/Index', [
            'groups' => [
                'data' => $ledger->groups($ulids->take(self::PER_PAGE)->all()),
                'next' => $next === null ? null : $request->fullUrlWithQuery(['before' => $next]),
                'first' => $before === '' ? null : $request->fullUrlWithoutQuery(['before']),
            ],
            'daily_totals' => $user === null && $task === null ? $ledger->dailyTotals($from, $to) : null,
            'filters' => [
                'user' => $user === null ? null : ['ulid' => $user->ulid, 'display_name' => $user->display_name],
                'task' => $task === null ? null : ['ulid' => $task->ulid, 'title' => $task->title],
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
            ],
        ]);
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
