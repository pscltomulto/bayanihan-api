<?php

namespace App\Models;

use App\Services\StandingService;
use Database\Factories\UserStatsFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One row per user with the counters that change often, kept off the users row (decision 0001 #4).
 *
 * @property int $user_id
 * @property string $rating_avg
 * @property int $rating_count
 * @property int $rating_sum
 * @property int $tasks_done
 * @property int $tasks_posted
 * @property int $tasks_cancelled
 * @property int $dropouts
 * @property int $disputes_opened
 * @property int $disputes_lost
 * @property int $reports_received
 * @property Carbon|null $last_completed_at
 * @property int $standing
 * @property Carbon|null $updated_at
 */
class UserStats extends Model
{
    /** @use HasFactory<UserStatsFactory> */
    use HasFactory;

    public const CREATED_AT = null;

    protected $table = 'user_stats';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rating_avg' => 'decimal:1',
            'rating_count' => 'integer',
            'rating_sum' => 'integer',
            'tasks_done' => 'integer',
            'tasks_posted' => 'integer',
            'tasks_cancelled' => 'integer',
            'dropouts' => 'integer',
            'disputes_opened' => 'integer',
            'disputes_lost' => 'integer',
            'reports_received' => 'integer',
            'last_completed_at' => 'datetime',
            'standing' => 'integer',
        ];
    }

    /**
     * Below the fair band: listed for admin review (Phase 8), never blocked.
     *
     * @param  Builder<UserStats>  $query
     */
    public function scopeFlaggedForReview(Builder $query): void
    {
        $query->where('standing', '<', StandingService::BAND_FAIR_MIN);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
