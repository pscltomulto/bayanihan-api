<?php

namespace Tests\Support;

use App\Enums\ModerationAction;
use App\Enums\RatedRole;
use App\Enums\TaskStatus;
use App\Models\Dispute;
use App\Models\ModerationWord;
use App\Models\Task;
use App\Models\User;
use App\Services\Push\FakePushSender;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WorkFixtures as W;

/**
 * Test-only setup for the Phase 7 rating, dispute, report and post-pick
 * cancel tests.
 *
 * State a test is not about (a completed task, a one-sided rating, an open
 * dispute, earlier reports) is built with plain inserts, never with the
 * services under test. Expected averages are computed here with integer
 * arithmetic (round half up to one decimal), never read back from the code.
 */
final class TrustFixtures
{
    /** The caller's own rating (POST /tasks/{ulid}/rating, TaskResource.rating.mine). */
    public const RATING_KEYS = ['ulid', 'stars', 'comment', 'role_of_rated', 'visible', 'created_at'];

    /** GET /users/{ulid}/ratings items; from has TaskFixtures::POSTER_BLOCK_KEYS. */
    public const PUBLIC_RATING_KEYS = ['ulid', 'stars', 'comment', 'role_of_rated', 'from', 'created_at'];

    /** TaskResource.rating: the parties of a completed task only. */
    public const TASK_RATING_KEYS = ['mine', 'theirs', 'can_rate', 'rate_until'];

    public const DISPUTE_KEYS = ['ulid', 'task_ulid', 'reason', 'status', 'opened_by', 'statements', 'evidence', 'response_due_at', 'decision_due_at', 'outcome', 'worker_share', 'admin_note', 'resolved_at', 'created_at'];

    /** TaskResource.dispute */
    public const DISPUTE_SUMMARY_KEYS = ['ulid', 'status', 'reason', 'opened_by', 'response_due_at', 'decision_due_at'];

    public const EVIDENCE_KEYS = ['ulid', 'url', 'created_at'];

    /** requested_by: poster | worker | null (nothing pending); cooldown_until: the viewer's own side only */
    public const CANCEL_REQUEST_KEYS = ['requested_by', 'requested_at', 'cooldown_until'];

    public const REPORT_KEYS = ['type', 'target', 'reason', 'status', 'created_at'];

    public const TRUST_FORBIDDEN_KEYS = ['id', 'task_id', 'from_user_id', 'to_user_id', 'opened_by_id', 'user_id', 'path', 'reporter_id', 'reported_user_id', 'reportable_id', 'reportable_type', 'details', 'admin_user_id', 'reviewed_by', 'version'];

    /** Route names (without the api.v1. prefix) of the Phase 7 endpoints. */
    public const ROUTES = [
        'tasks.rating', 'users.ratings.index', 'tasks.dispute', 'disputes.show', 'disputes.statement',
        'disputes.evidence.store', 'disputes.evidence.show', 'reports.store',
        'tasks.cancel-request.store', 'tasks.cancel-request.accept', 'tasks.cancel-request.destroy',
    ];

    public const BLOCK_WORD = 'forbiddenword';

    public const STATEMENT = 'Hindi malinis ang loob ng kotse, may mantsa pa sa upuan.';

    public const TITLE = 'Car wash sa Piapi';

    /**
     * Boot the Phase 6 fixtures and fail unless the named routes exist.
     */
    public static function boot(string ...$routes): FakePushSender
    {
        return W::boot(...$routes);
    }

    public static function blockWord(): void
    {
        ModerationWord::factory()->create(['word' => self::BLOCK_WORD, 'action' => ModerationAction::Block]);
    }

    // --- people -------------------------------------------------------------------------

    /**
     * Ana the poster and Ben the worker, funded poster, both standing 100.
     *
     * @return array{0: User, 1: User}
     */
    public static function pair(int $posterStanding = 100, int $workerStanding = 100): array
    {
        [$poster, $worker] = W::pair($posterStanding, $workerStanding);
        $poster->forceFill(['display_name' => 'Ana'])->save();
        $worker->forceFill(['display_name' => 'Ben'])->save();

        return [$poster->fresh(), $worker->fresh()];
    }

    public static function suspend(User $user): void
    {
        $user->forceFill(['status' => 'suspended'])->save();
    }

    // --- tasks --------------------------------------------------------------------------

    /**
     * A task completed $daysAgo days ago (plain updates, escrow still locked, no payout).
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function completed(User $poster, User $worker, int|float $daysAgo = 0, array $attributes = []): Task
    {
        return W::completedAgo($poster, $worker, $daysAgo, $attributes + ['title' => self::TITLE]);
    }

    /**
     * A task completed $minutes minutes ago.
     */
    public static function completedMinutesAgo(User $poster, User $worker, int $minutes): Task
    {
        $task = self::completed($poster, $worker);
        DB::table('tasks')->where('id', $task->id)->update(['completed_at' => now()->subMinutes($minutes)]);

        return $task->fresh();
    }

    /**
     * An assigned task accepted $hours hours ago, with the given deadline.
     */
    public static function acceptedAgo(User $poster, User $worker, float $hours, ?Carbon $deadline = null): Task
    {
        $task = W::assigned($poster, $worker, ['title' => self::TITLE]);
        DB::table('tasks')->where('id', $task->id)->update([
            'accepted_at' => now()->subMinutes((int) round($hours * 60)),
            'deadline_at' => $deadline ?? now()->addDays(5),
        ]);

        return $task->fresh();
    }

    // --- ratings ------------------------------------------------------------------------

    /**
     * A rating row inserted directly: from one party of the task to the other.
     */
    public static function rating(Task $task, User $from, int $stars, bool $visible = false, ?string $comment = null, ?Carbon $createdAt = null): object
    {
        $byPoster = $from->id === $task->poster_id;
        $id = DB::table('ratings')->insertGetId([
            'ulid' => strtolower((string) Str::ulid()),
            'task_id' => $task->id,
            'from_user_id' => $from->id,
            'to_user_id' => $byPoster ? $task->worker_id : $task->poster_id,
            'role_of_rated' => $byPoster ? RatedRole::Worker->value : RatedRole::Poster->value,
            'stars' => $stars,
            'comment' => $comment,
            'visible' => $visible,
            'created_at' => $createdAt ?? now(),
        ]);
        DB::table('tasks')->where('id', $task->id)->update([$byPoster ? 'poster_rated' : 'worker_rated' => true]);

        return DB::table('ratings')->where('id', $id)->first();
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public static function rate(User $from, Task|string $task, int|string|float|null $stars = 5, ?string $comment = null, array $body = []): TestResponse
    {
        $payload = $body + array_filter(['stars' => $stars, 'comment' => $comment], fn ($value) => $value !== null);

        return A::call($from, 'POST', '/api/v1/tasks/'.W::ulid($task).'/rating', $payload);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public static function userRatings(User $viewer, User|string $user, array $query = []): TestResponse
    {
        return A::call($viewer, 'GET', '/api/v1/users/'.($user instanceof User ? $user->ulid : $user).'/ratings', $query);
    }

    // --- disputes -----------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function disputeBody(array $overrides = []): array
    {
        return $overrides + ['reason' => 'poor_quality', 'statement' => self::STATEMENT];
    }

    /**
     * Multipart POST /tasks/{ulid}/dispute with the default reason and statement.
     *
     * @param  array<string, mixed>  $body
     */
    public static function dispute(User $poster, Task|string $task, array $body = [], bool $defaults = true): TestResponse
    {
        return W::multipart($poster, '/api/v1/tasks/'.W::ulid($task).'/dispute', $defaults ? self::disputeBody($body) : $body);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public static function statement(User $user, Dispute|string $dispute, array $body): TestResponse
    {
        return W::multipart($user, '/api/v1/disputes/'.self::disputeUlid($dispute).'/statement', $body);
    }

    /**
     * @param  list<UploadedFile>  $photos
     */
    public static function evidence(User $user, Dispute|string $dispute, array $photos): TestResponse
    {
        return W::multipart($user, '/api/v1/disputes/'.self::disputeUlid($dispute).'/evidence', ['photos' => $photos]);
    }

    public static function showDispute(User $viewer, Dispute|string $dispute): TestResponse
    {
        return A::call($viewer, 'GET', '/api/v1/disputes/'.self::disputeUlid($dispute));
    }

    public static function disputeUlid(Dispute|string $dispute): string
    {
        return is_string($dispute) ? $dispute : $dispute->ulid;
    }

    /**
     * A dispute row opened by the task's poster, inserted directly; the task moves to disputed
     * unless the dispute is resolved.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function disputeRow(Task $task, array $attributes = []): Dispute
    {
        $id = DB::table('disputes')->insertGetId($attributes + [
            'ulid' => strtolower((string) Str::ulid()),
            'task_id' => $task->id,
            'opened_by' => $task->poster_id,
            'reason' => 'poor_quality',
            'statement_poster' => self::STATEMENT,
            'statement_worker' => null,
            'status' => 'awaiting_response',
            'response_due_at' => now()->addHours(24),
            'decision_due_at' => now()->addHours(72),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if (($attributes['status'] ?? 'awaiting_response') !== 'resolved') {
            DB::table('tasks')->where('id', $task->id)->update(['status' => TaskStatus::Disputed->value, 'auto_release_at' => null, 'version' => DB::raw('version + 1')]);
        }

        return Dispute::query()->findOrFail($id);
    }

    /**
     * A resolved dispute row (Phase 8 style) on a task that is now completed.
     */
    public static function resolvedDispute(Task $task): Dispute
    {
        return self::disputeRow($task, ['status' => 'resolved', 'outcome' => 'release_worker', 'resolved_at' => now()]);
    }

    /**
     * Evidence rows with files on the proofs disk, inserted directly.
     *
     * @return list<object>
     */
    public static function evidenceRows(Dispute $dispute, User $user, int $count): array
    {
        $task = Task::query()->findOrFail($dispute->task_id);
        $rows = [];

        for ($i = 0; $i < $count; $i++) {
            $path = "proofs/disputes/{$task->ulid}/".Str::random(40).'.jpg';
            Storage::disk('proofs')->put($path, ImageFixtures::jpegBytes(ImageFixtures::markedImage()));
            $id = DB::table('dispute_evidence')->insertGetId([
                'ulid' => strtolower((string) Str::ulid()), 'dispute_id' => $dispute->id, 'user_id' => $user->id, 'path' => $path, 'created_at' => now(),
            ]);
            $rows[] = DB::table('dispute_evidence')->where('id', $id)->first();
        }

        return $rows;
    }

    // --- reports ------------------------------------------------------------------------

    public static function report(User $reporter, string $type, string $target, string $reason = 'scam', ?string $details = null, array $extra = []): TestResponse
    {
        return A::call($reporter, 'POST', '/api/v1/reports', $extra + array_filter(['type' => $type, 'target' => $target, 'reason' => $reason, 'details' => $details], fn ($v) => $v !== null));
    }

    /**
     * A report row inserted directly (reportable_type is the morph alias).
     */
    public static function reportRow(User $reporter, string $type, int $reportableId, int $reportedUserId, string $status = 'open'): int
    {
        return DB::table('reports')->insertGetId([
            'reporter_id' => $reporter->id, 'reportable_type' => $type, 'reportable_id' => $reportableId,
            'reported_user_id' => $reportedUserId, 'reason' => 'scam', 'details' => null, 'status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // --- post-pick cancels -------------------------------------------------------------

    public static function requestCancel(User $user, Task|string $task): TestResponse
    {
        return A::call($user, 'POST', '/api/v1/tasks/'.W::ulid($task).'/cancel-request');
    }

    public static function acceptCancel(User $user, Task|string $task): TestResponse
    {
        return A::call($user, 'POST', '/api/v1/tasks/'.W::ulid($task).'/cancel-request/accept');
    }

    public static function dropCancel(User $user, Task|string $task): TestResponse
    {
        return A::call($user, 'DELETE', '/api/v1/tasks/'.W::ulid($task).'/cancel-request');
    }

    // --- reads and invariants ----------------------------------------------------------

    /**
     * ROUND(sum / count, 1) as MySQL DECIMAL(2,1) text, by integer arithmetic (half up).
     */
    public static function average(int $sum, int $count): string
    {
        if ($count === 0) {
            return '0.0';
        }

        $tenths = intdiv(20 * $sum + $count, 2 * $count);

        return intdiv($tenths, 10).'.'.($tenths % 10);
    }

    /**
     * @return array{avg: string, count: int, sum: int}
     */
    public static function ratingStats(User|int $user): array
    {
        $row = W::stats($user);

        return ['avg' => (string) $row->rating_avg, 'count' => (int) $row->rating_count, 'sum' => (int) $row->rating_sum];
    }

    /**
     * @return array{sum: int, count: int}|null
     */
    public static function categoryRating(User|int $user, ?int $categoryId = null): ?array
    {
        $row = DB::table('user_category_stats')
            ->where('user_id', $user instanceof User ? $user->id : $user)
            ->where('category_id', $categoryId ?? T::category()->id)
            ->first(['rating_sum', 'rating_count']);

        return $row === null ? null : ['sum' => (int) $row->rating_sum, 'count' => (int) $row->rating_count];
    }

    public static function disputesOpened(User $user): int
    {
        return (int) W::stats($user)->disputes_opened;
    }

    public static function reportsReceived(User $user): int
    {
        return (int) W::stats($user)->reports_received;
    }

    /**
     * Every user's rating stats equal their visible ratings; every category row equals the visible
     * worker-role ratings in that category; the rated flags match the rows; at most two ratings a task.
     */
    public static function assertRatingInvariants(): void
    {
        $visible = DB::table('ratings')->where('visible', true)->get();

        foreach (DB::table('user_stats')->get(['user_id', 'rating_avg', 'rating_count', 'rating_sum']) as $row) {
            $mine = $visible->where('to_user_id', $row->user_id);
            $sum = (int) $mine->sum('stars');
            expect((int) $row->rating_count)->toBe($mine->count(), "rating_count of user {$row->user_id}")
                ->and((int) $row->rating_sum)->toBe($sum, "rating_sum of user {$row->user_id}")
                ->and((string) $row->rating_avg)->toBe(self::average($sum, $mine->count()), "rating_avg of user {$row->user_id}");
        }

        $expected = DB::table('ratings')->join('tasks', 'tasks.id', '=', 'ratings.task_id')
            ->where('ratings.visible', true)->where('ratings.role_of_rated', 'worker')
            ->groupBy('ratings.to_user_id', 'tasks.category_id')
            ->selectRaw('ratings.to_user_id AS user_id, tasks.category_id, SUM(ratings.stars) AS s, COUNT(*) AS c')
            ->get()->mapWithKeys(fn (object $r) => ["{$r->user_id}:{$r->category_id}" => [(int) $r->s, (int) $r->c]]);
        $actual = DB::table('user_category_stats')->get()
            ->filter(fn (object $r) => (int) $r->rating_count > 0 || (int) $r->rating_sum > 0)
            ->mapWithKeys(fn (object $r) => ["{$r->user_id}:{$r->category_id}" => [(int) $r->rating_sum, (int) $r->rating_count]]);
        expect($actual->sortKeys()->all())->toBe($expected->sortKeys()->all(), 'user_category_stats ratings equal the visible worker ratings');

        foreach (DB::table('tasks')->get(['id', 'poster_id', 'worker_id', 'poster_rated', 'worker_rated']) as $task) {
            $ratings = DB::table('ratings')->where('task_id', $task->id)->get();
            expect($ratings->count())->toBeLessThanOrEqual(2)
                ->and($ratings->pluck('from_user_id')->unique()->count())->toBe($ratings->count())
                ->and((bool) $task->poster_rated)->toBe($ratings->where('from_user_id', $task->poster_id)->isNotEmpty(), "poster_rated of task {$task->id}")
                ->and((bool) $task->worker_rated)->toBe($task->worker_id !== null && $ratings->where('from_user_id', $task->worker_id)->isNotEmpty(), "worker_rated of task {$task->id}");
        }
    }

    /**
     * disputed <=> exactly one unresolved dispute, never a settle group on a disputed task and the
     * poster's locked bucket still covers the points; report_count equals the task's reports.
     */
    public static function assertTaskTrustInvariants(Task $task): void
    {
        $fresh = Task::query()->withTrashed()->findOrFail($task->id);
        $unresolved = DB::table('disputes')->where('task_id', $task->id)->where('status', '!=', 'resolved')->count();

        expect($unresolved)->toBe($fresh->status === TaskStatus::Disputed ? 1 : 0, 'disputed <=> one unresolved dispute')
            ->and((int) $fresh->report_count)->toBe(DB::table('reports')->where('reportable_type', 'task')->where('reportable_id', $task->id)->count(), 'report_count equals the reports');

        if ($fresh->status === TaskStatus::Disputed) {
            expect(W::settleGroups($fresh))->toBe(0)
                ->and($fresh->auto_release_at)->toBeNull()
                ->and(WalletFixtures::wallet($fresh->poster_id)->locked)->toBeGreaterThanOrEqual($fresh->points);
        }

        if ($fresh->status === TaskStatus::Cancelled && in_array($fresh->cancel_reason?->value, ['no_start', 'mutual'], true)) {
            expect(T::ledgerGroups($fresh, 'refund'))->toBe(1);
        }

        expect(W::settleGroups($fresh))->toBeLessThanOrEqual(1);
        W::assertGroupsBalanced($fresh);
        self::assertRatingInvariants();
    }

    /**
     * Notification titles and bodies of a user, joined, for leak checks.
     */
    public static function noticeText(User|int|null $user = null): string
    {
        return A::notices($user)->map(fn (array $n) => ($n['data']['title'] ?? '').' '.($n['data']['body'] ?? ''))->implode("\n");
    }
}
