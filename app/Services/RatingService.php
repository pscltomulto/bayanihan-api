<?php

namespace App\Services;

use App\Enums\NotificationKind;
use App\Enums\RatedRole;
use App\Enums\TaskStatus;
use App\Exceptions\Domain\AlreadyRated;
use App\Exceptions\Domain\ContentBlocked;
use App\Exceptions\Domain\InvalidTransition;
use App\Exceptions\Domain\RatingClosed;
use App\Models\Rating;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskNotice;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Ratings after a completed task (decision 0007 Q11, Q12). A rating stays
 * hidden until both sides rated or timers.rating_reveal_days passed since the
 * completion; only visible ratings count in user_stats and, for ratings of the
 * worker, in user_category_stats. Lock order: task → ratings → user_stats
 * (ascending user_id) → user_category_stats.
 */
class RatingService
{
    public const COMMENT_MAX = 300;

    public function __construct(
        private readonly ModerationFilter $moderation,
        private readonly ContactMasker $masker,
    ) {}

    /**
     * Rate the other side of a completed task. The same stars and masked
     * comment again answer the stored rating (wasRecentlyCreated false).
     */
    public function rate(User $from, Task $task, int $stars, ?string $comment): Rating
    {
        return DB::transaction(function () use ($from, $task, $stars, $comment): Rating {
            $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
            // The controller checks the policy too; this repeats it on the locked row for callers that skip it.
            Gate::forUser($from)->authorize('rate', $task);

            if ($task->status !== TaskStatus::Completed || $task->completed_at === null || $task->worker_id === null) {
                throw new InvalidTransition($task->status->value, 'Only a completed task can be rated.');
            }

            $masked = $comment === null ? null : mb_substr($this->masker->mask($comment), 0, self::COMMENT_MAX);
            $existing = Rating::query()->where('task_id', $task->id)->where('from_user_id', $from->id)->first();

            if ($existing !== null) {
                if ($existing->stars === $stars && $existing->comment === $masked) {
                    return $existing;
                }

                throw new AlreadyRated($existing->created_at->utc()->toIso8601ZuluString());
            }

            $rateUntil = $task->completed_at->copy()->addDays((int) Settings::get('timers.rating_window_days'));

            if (now()->greaterThan($rateUntil)) {
                throw new RatingClosed($rateUntil->utc()->toIso8601ZuluString());
            }

            if ($comment !== null && $this->moderation->check(['comment' => $comment])->action === ModerationResult::BLOCK) {
                throw new ContentBlocked(['comment']);
            }

            $byPoster = $from->id === $task->poster_id;
            $toUserId = $byPoster ? $task->worker_id : $task->poster_id;
            $rating = (new Rating)->forceFill([
                'task_id' => $task->id,
                'from_user_id' => $from->id,
                'to_user_id' => $toUserId,
                'role_of_rated' => $byPoster ? RatedRole::Worker : RatedRole::Poster,
                'stars' => $stars,
                'comment' => $masked,
                'visible' => false,
            ]);
            $rating->save();
            Task::query()->whereKey($task->id)->update([$byPoster ? 'poster_rated' : 'worker_rated' => true]);

            $ratings = Rating::query()->where('task_id', $task->id)->orderBy('id')->lockForUpdate()->get();

            if ($ratings->count() === 2 || $this->revealIsDue($task)) {
                $this->reveal($task, $ratings);
            }

            if ($ratings->count() === 1) {
                $name = $from->display_name ?? 'Your neighbor';
                User::withTrashed()->findOrFail($toUserId)->notify(new TaskNotice(
                    NotificationKind::RateReminder, 'You were rated', "{$name} rated you for \"{$task->title}\". Rate {$name} to see it.", $task->ulid,
                ));
            }

            return $rating->refresh();
        }, 3);
    }

    /**
     * The reveal job's step for one task: under the task and ratings locks,
     * reveal its hidden ratings once timers.rating_reveal_days have passed.
     *
     * @return int the ratings revealed now
     */
    public function revealDue(Task $task): int
    {
        return DB::transaction(function () use ($task): int {
            $task = Task::query()->whereKey($task->id)->lockForUpdate()->first();

            if ($task === null || ! $this->revealIsDue($task)) {
                return 0;
            }

            return $this->reveal($task, Rating::query()->where('task_id', $task->id)->orderBy('id')->lockForUpdate()->get());
        }, 3);
    }

    private function revealIsDue(Task $task): bool
    {
        return $task->completed_at !== null
            && now()->greaterThanOrEqualTo($task->completed_at->copy()->addDays((int) Settings::get('timers.rating_reveal_days')));
    }

    /**
     * Flip each hidden rating with a guarded UPDATE; only a row that changed
     * adds to the stats, so a reveal racing another one counts once.
     *
     * @param  Collection<int, Rating>  $ratings
     */
    private function reveal(Task $task, Collection $ratings): int
    {
        $revealed = $ratings->filter(fn (Rating $rating) => ! $rating->visible
            && Rating::query()->whereKey($rating->id)->where('visible', false)->update(['visible' => true]) === 1);
        $now = Carbon::now();

        // MySQL evaluates single-table UPDATE assignments left to right, so the average reads the new sum and count.
        foreach ($revealed->sortBy('to_user_id') as $rating) {
            DB::update(
                'UPDATE user_stats SET rating_sum = rating_sum + ?, rating_count = rating_count + 1, rating_avg = ROUND(rating_sum / rating_count, 1), updated_at = ? WHERE user_id = ?',
                [$rating->stars, $now, $rating->to_user_id],
            );
        }

        foreach ($revealed->filter(fn (Rating $rating) => $rating->role_of_rated === RatedRole::Worker) as $rating) {
            DB::statement(
                'INSERT INTO user_category_stats (user_id, category_id, rating_sum, rating_count) VALUES (?, ?, ?, 1)
                 ON DUPLICATE KEY UPDATE rating_sum = rating_sum + VALUES(rating_sum), rating_count = rating_count + 1',
                [$rating->to_user_id, $task->category_id, $rating->stars],
            );
        }

        return $revealed->count();
    }
}
