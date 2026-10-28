<?php

namespace App\Services;

use App\Enums\StandingReason;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\User;
use App\Notifications\StandingLowered;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Standing is a 0-100 behaviour score, unrelated to wallet points (decision 0005).
 * Changes are single atomic UPDATEs on user_stats inside the caller's
 * transaction; the poster's task bands are refreshed after commit, because
 * locking task rows after user_stats would break the lock order.
 */
class StandingService
{
    public const MAX = 100;

    public const PENALTY = 10;

    public const REWARD = 2;

    public const BAND_GOOD_MIN = 80;

    public const BAND_FAIR_MIN = 50;

    public const BAND_GOOD = 2;

    public const BAND_FAIR = 1;

    public const BAND_LOW = 0;

    public static function band(int $standing): int
    {
        return match (true) {
            $standing >= self::BAND_GOOD_MIN => self::BAND_GOOD,
            $standing >= self::BAND_FAIR_MIN => self::BAND_FAIR,
            default => self::BAND_LOW,
        };
    }

    public function penalise(int $userId, StandingReason $reason, ?Task $task = null): int
    {
        $standing = $this->change($userId, 'IF(standing >= ?, standing - ?, 0)', [self::PENALTY, self::PENALTY]);

        User::query()->findOrFail($userId)->notify(new StandingLowered($reason, $standing, $task?->ulid));

        return $standing;
    }

    public function reward(int $userId): int
    {
        return $this->change($userId, 'LEAST(standing + ?, ?)', [self::REWARD, self::MAX]);
    }

    public function refreshTaskBands(int $userId): int
    {
        return DB::update(
            'UPDATE tasks t JOIN user_stats s ON s.user_id = t.poster_id
             SET t.standing_band = CASE WHEN s.standing >= ? THEN ? WHEN s.standing >= ? THEN ? ELSE ? END
             WHERE t.poster_id = ? AND t.status IN (?, ?) AND t.deleted_at IS NULL',
            [self::BAND_GOOD_MIN, self::BAND_GOOD, self::BAND_FAIR_MIN, self::BAND_FAIR, self::BAND_LOW, $userId, TaskStatus::Open->value, TaskStatus::Assigned->value],
        );
    }

    /**
     * @param  list<int>  $bindings
     */
    private function change(int $userId, string $expression, array $bindings): int
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Standing changes must run inside the caller\'s transaction.');
        }

        DB::update(
            "UPDATE user_stats SET standing = {$expression}, updated_at = ? WHERE user_id = ?",
            [...$bindings, now(), $userId],
        );

        // The UPDATE holds the row lock, so this reads our own write.
        $standing = (int) DB::table('user_stats')->where('user_id', $userId)->value('standing');

        DB::afterCommit(fn () => $this->refreshTaskBands($userId));

        return $standing;
    }
}
