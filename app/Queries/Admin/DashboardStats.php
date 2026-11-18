<?php

namespace App\Queries\Admin;

use App\Enums\CashInStatus;
use App\Enums\CashOutStatus;
use App\Enums\DisputeStatus;
use App\Enums\FraudFlagStatus;
use App\Enums\ReportStatus;
use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Enums\VerificationStatus;
use App\Models\CashOut;
use App\Services\Admin\FraudService;
use App\Services\CashOutService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The dashboard numbers, cached for a minute. "Today" is the
 * Manila day. Money numbers are always computed; the controller drops them
 * for roles without money.view, and the fraud queue for roles without
 * fraud.manage. Cash-ins and cash-outs stay 0 until payments are live.
 * Failed payouts counts every payout that needs staff: failed, held (not
 * the fraud and dormant review holds) and stuck processing
 * (CashOut::stuckPayouts()).
 *
 * @phpstan-type Queue array{count: int, oldest_at: string|null, due_at: string|null, overdue: int, url: string}
 * @phpstan-type Stats array{
 *     stats: array{tasks_posted_today: int, tasks_completed_today: int, tasks_disputed_today: int, escrow_points: int, cash_ins_today: int, cash_outs_today: int},
 *     queues: array{verifications: Queue, disputes: Queue, reports: Queue, low_standing: Queue, failed_payouts: Queue, fraud_flags: Queue}
 * }
 */
class DashboardStats
{
    public const CACHE_KEY = 'admin:dashboard';

    public const CACHE_SECONDS = 60;

    public const LOW_STANDING = 50;

    private const TARGET_HOURS = 24;

    /**
     * @return Stats
     */
    public function get(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn () => $this->compute());
    }

    /**
     * @return Stats
     */
    private function compute(): array
    {
        $now = CarbonImmutable::now('UTC');
        $dayStart = $now->setTimezone((string) config('app.display_timezone'))->startOfDay()->utc();
        $dayEnd = $dayStart->addDay();
        $day = [$dayStart->toDateTimeString(), $dayEnd->toDateTimeString()];
        $targetCutoff = $now->subHours(self::TARGET_HOURS)->toDateTimeString();

        $postedToday = DB::table('tasks')->where('created_at', '>=', $day[0])->where('created_at', '<', $day[1])->where('moderation', '!=', TaskModeration::Held->value)->count();
        $completedToday = DB::table('tasks')->where('completed_at', '>=', $day[0])->where('completed_at', '<', $day[1])->count();

        $unresolved = [DisputeStatus::AwaitingResponse->value, DisputeStatus::Open->value];
        $disputes = DB::table('disputes')
            ->where(fn (Builder $query) => $query
                ->whereIn('status', $unresolved)
                ->orWhere(fn (Builder $today) => $today->where('created_at', '>=', $day[0])->where('created_at', '<', $day[1])))
            ->selectRaw(
                'SUM(created_at >= ? AND created_at < ?) AS opened_today, SUM(status != ?) AS unresolved, SUM(status != ? AND decision_due_at < ?) AS overdue',
                [...$day, DisputeStatus::Resolved->value, DisputeStatus::Resolved->value, $now->toDateTimeString()],
            )->first();
        $disputeHead = DB::table('disputes')->whereIn('status', $unresolved)->orderBy('decision_due_at')->orderBy('id')->first(['created_at', 'decision_due_at']);

        $verifications = DB::table('verifications')->where('status', VerificationStatus::Pending->value)
            ->selectRaw('COUNT(*) AS waiting, MIN(created_at) AS oldest_at, SUM(created_at < ?) AS overdue', [$targetCutoff])
            ->first();

        $reportTargets = DB::query()
            ->fromSub(DB::table('reports')->where('status', ReportStatus::Open->value)->groupBy('reportable_type', 'reportable_id')->selectRaw('MIN(created_at) AS first_at'), 'targets')
            ->selectRaw('COUNT(*) AS waiting, MIN(first_at) AS oldest_at, SUM(first_at < ?) AS overdue', [$targetCutoff])
            ->first();

        $held = DB::table('tasks')->where('moderation', TaskModeration::Held->value)->where('status', TaskStatus::Open->value)->whereNull('deleted_at')
            ->selectRaw('COUNT(*) AS waiting, MIN(created_at) AS oldest_at, SUM(created_at < ?) AS overdue', [$targetCutoff])
            ->first();

        $lowStanding = DB::table('user_stats')->join('users', 'users.id', '=', 'user_stats.user_id')
            ->where('user_stats.standing', '<', self::LOW_STANDING)
            ->whereNull('users.deleted_at')
            ->where('users.status', '!=', UserStatus::Closed->value)
            ->where('users.phone', '!=', config('bayanihan.platform_user_phone'))
            ->count();

        $stuck = CashOut::stuckPayouts()->reorder()->select('id')->toBase();
        $needsStaff = '(status = ? OR (status = ? AND (held_reason IS NULL OR held_reason NOT IN (?, ?))) OR id IN ('.$stuck->toSql().'))';
        $needsStaffBindings = [CashOutStatus::Failed->value, CashOutStatus::Held->value, ...CashOutService::REVIEW_HOLDS, ...$stuck->getBindings()];
        $cashOuts = DB::table('cash_outs')->selectRaw(
            'SUM(CASE WHEN status = ? AND paid_at >= ? AND paid_at < ? THEN points ELSE 0 END) AS paid_today, '
            ."SUM({$needsStaff}) AS failed, "
            ."MIN(CASE WHEN {$needsStaff} THEN created_at END) AS failed_oldest_at, "
            ."SUM({$needsStaff} AND created_at < ?) AS failed_overdue",
            [CashOutStatus::Paid->value, ...$day, ...$needsStaffBindings, ...$needsStaffBindings, ...$needsStaffBindings, $day[0]],
        )->first();

        $fraudFlags = DB::table('fraud_flags')->where('status', FraudFlagStatus::Open->value)
            ->selectRaw('COUNT(*) AS waiting, MIN(created_at) AS oldest_at, SUM(created_at < ?) AS overdue', [$now->subHours(FraudService::TARGET_HOURS)->toDateTimeString()])
            ->first();

        $paymentsLive = (bool) config('bayanihan.payments_live');
        $reportOldest = array_filter([$reportTargets->oldest_at ?? null, $held->oldest_at ?? null]);

        return [
            'stats' => [
                'tasks_posted_today' => $postedToday,
                'tasks_completed_today' => $completedToday,
                'tasks_disputed_today' => (int) ($disputes->opened_today ?? 0),
                'escrow_points' => (int) DB::table('wallets')->sum('locked'),
                'cash_ins_today' => $paymentsLive ? (int) DB::table('cash_ins')->where('status', CashInStatus::Paid->value)->where('paid_at', '>=', $day[0])->where('paid_at', '<', $day[1])->sum('points') : 0,
                'cash_outs_today' => $paymentsLive ? (int) ($cashOuts->paid_today ?? 0) : 0,
            ],
            'queues' => [
                'verifications' => self::queue((int) ($verifications->waiting ?? 0), $verifications->oldest_at ?? null, (int) ($verifications->overdue ?? 0), '/admin/verifications'),
                'disputes' => self::queue((int) ($disputes->unresolved ?? 0), $disputeHead->created_at ?? null, (int) ($disputes->overdue ?? 0), '/admin/disputes', $disputeHead->decision_due_at ?? null),
                'reports' => self::queue(
                    (int) ($reportTargets->waiting ?? 0) + (int) ($held->waiting ?? 0),
                    $reportOldest === [] ? null : min($reportOldest),
                    (int) ($reportTargets->overdue ?? 0) + (int) ($held->overdue ?? 0),
                    '/admin/reports',
                ),
                'low_standing' => self::queue($lowStanding, null, 0, '/admin/users?low_standing=1'),
                'failed_payouts' => self::queue((int) ($cashOuts->failed ?? 0), $cashOuts->failed_oldest_at ?? null, (int) ($cashOuts->failed_overdue ?? 0), '/admin/cash-outs?status=failed'),
                'fraud_flags' => self::queue((int) ($fraudFlags->waiting ?? 0), $fraudFlags->oldest_at ?? null, (int) ($fraudFlags->overdue ?? 0), '/admin/fraud-flags'),
            ],
        ];
    }

    /**
     * @return Queue
     */
    private static function queue(int $count, ?string $oldestAt, int $overdue, string $url, ?string $dueAt = null): array
    {
        return [
            'count' => $count,
            'oldest_at' => $oldestAt === null ? null : CarbonImmutable::parse($oldestAt, 'UTC')->toIso8601ZuluString(),
            'due_at' => $dueAt === null ? null : CarbonImmutable::parse($dueAt, 'UTC')->toIso8601ZuluString(),
            'overdue' => $overdue,
            'url' => $url,
        ];
    }
}
