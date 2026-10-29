<?php

namespace App\Queries;

use App\Enums\ApplicationStatus;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\Task;
use App\Services\StandingService;
use App\Support\DistanceBand;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The poster's applicant list, at most 16 rows, so it comes back whole. Every
 * sort starts with the worker's live standing band, descending (decision
 * 0005), and ends on (created_at, ulid) ascending. Rating and tasks_done are
 * read live from the worker; category_done is the snapshot taken at apply time.
 */
class ApplicantListQuery
{
    public const SORTS = ['best_match', 'rating', 'experience', 'nearest', 'earliest'];

    public const DEFAULT_SORT = 'best_match';

    public function __construct(
        private readonly Task $task,
        private readonly string $sort,
        private readonly bool $verifiedOnly,
        private readonly ?int $minRating,
        private readonly bool $includeNotSelected,
    ) {}

    /**
     * @return Collection<int, Application>
     */
    public function get(): Collection
    {
        $statuses = [ApplicationStatus::Pending, ApplicationStatus::Accepted];

        if ($this->includeNotSelected) {
            $statuses[] = ApplicationStatus::NotSelected;
        }

        $query = Application::query()
            ->select('applications.*')
            ->join('users', 'users.id', '=', 'applications.worker_id')
            ->join('user_stats', 'user_stats.user_id', '=', 'applications.worker_id')
            ->where('applications.task_id', $this->task->id)
            ->whereNull('users.deleted_at')
            ->whereIn('applications.status', $statuses)
            ->when($this->verifiedOnly, fn (Builder $q) => $q->where('users.tier', Tier::IdVerified->value))
            ->when($this->minRating !== null, fn (Builder $q) => $q->where('user_stats.rating_count', '>', 0)->where('user_stats.rating_avg', '>=', $this->minRating))
            ->with(['worker.stats', 'photos']);

        $query->orderByRaw(
            'CASE WHEN user_stats.standing >= ? THEN ? WHEN user_stats.standing >= ? THEN ? ELSE ? END DESC',
            [StandingService::BAND_GOOD_MIN, StandingService::BAND_GOOD, StandingService::BAND_FAIR_MIN, StandingService::BAND_FAIR, StandingService::BAND_LOW],
        );

        match ($this->sort) {
            'rating' => $query->orderByDesc('user_stats.rating_avg'),
            'experience' => $query->orderByDesc('applications.category_done')->orderByDesc('user_stats.tasks_done'),
            'nearest' => $query->orderByRaw(DistanceBand::ORDER_SQL),
            'earliest' => $query->orderBy('applications.earliest_start_at'),
            default => $query->orderByDesc('applications.match_score'),
        };

        return $query->orderBy('applications.created_at')->orderBy('applications.ulid')->get();
    }
}
