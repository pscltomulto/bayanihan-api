<?php

namespace App\Queries;

use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Support\Geo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * The public feed: open, clean, undeleted tasks before their deadline.
 *
 * With a location, MBRContains on a box around the circle uses the SPATIAL
 * index on approx_location, and ST_Distance_Sphere (same radius as Geo) trims
 * the corners and gives distance_m. It never touches task_locations.
 * Both sorts rank by the poster's standing band first (stored on the task,
 * decision 0005): nearest pages on (standing_band desc, distance_m, ulid),
 * newest on (standing_band, created_at, ulid) descending, both with PageCursor.
 */
class TaskFeedQuery
{
    public const SORT_NEAREST = 'nearest';

    public const SORT_NEWEST = 'newest';

    /** v2 since the band became the first key: a Phase 4 cursor fails its MAC (decision 0005). */
    private const NEAREST_SCOPE = 'feed.nearest.v2';

    private const NEWEST_SCOPE = 'feed.newest.v2';

    /** What a TaskCard reads; the photos relation is task photos only, by sort. */
    public const RELATIONS = ['category', 'barangay', 'poster.stats', 'taskPhotos'];

    public function __construct(
        private readonly ?Point $origin,
        private readonly ?int $radiusMeters,
        private readonly string $sort,
        private readonly ?int $categoryId = null,
        private readonly ?int $barangayId = null,
        private readonly ?int $minPoints = null,
    ) {}

    /**
     * @return Builder<Task>
     */
    public function builder(): Builder
    {
        $query = Task::query()
            ->select('tasks.*')
            ->where('tasks.status', TaskStatus::Open)
            ->where('tasks.moderation', TaskModeration::Clean)
            ->where('tasks.deadline_at', '>', now())
            ->when($this->categoryId !== null, fn (Builder $q) => $q->where('tasks.category_id', $this->categoryId))
            ->when($this->barangayId !== null, fn (Builder $q) => $q->where('tasks.barangay_id', $this->barangayId))
            ->when($this->minPoints !== null, fn (Builder $q) => $q->where('tasks.points', '>=', $this->minPoints));

        if ($this->origin !== null) {
            $query->selectRaw(
                "ST_Distance_Sphere(tasks.approx_location, ST_GeomFromText(?, 4326, 'axis-order=long-lat'), ?) AS distance_m",
                [$this->origin->toWkt(), Geo::EARTH_RADIUS_M],
            );
        }

        if ($this->origin !== null && $this->radiusMeters !== null) {
            $box = Geo::boundingBox($this->origin->latitude, $this->origin->longitude, $this->radiusMeters);
            $query->whereRaw("MBRContains(ST_GeomFromText(?, 4326, 'axis-order=long-lat'), tasks.approx_location)", [Geo::polygonWkt($box)])
                ->havingRaw('distance_m <= ?', [$this->radiusMeters]);
        }

        return $query;
    }

    /**
     * One page of tasks and the cursor of the next page (null on the last).
     *
     * @return array{0: Collection<int, Task>, 1: string|null}
     */
    public function page(int $perPage, ?string $cursor): array
    {
        $query = $this->builder()->with(self::RELATIONS)->orderByDesc('tasks.standing_band');

        if ($this->sort === self::SORT_NEWEST) {
            $query->orderByDesc('tasks.created_at')->orderByDesc('tasks.ulid');

            if ($cursor !== null) {
                [$band, $createdAt, $ulid] = PageCursor::decode($cursor, self::NEWEST_SCOPE, null, 3);
                $query->where(fn (Builder $q) => $q->where('tasks.standing_band', '<', $band)
                    ->orWhere(fn (Builder $q) => $q->where('tasks.standing_band', $band)
                        ->where(fn (Builder $q) => $q->where('tasks.created_at', '<', $createdAt)
                            ->orWhere(fn (Builder $q) => $q->where('tasks.created_at', $createdAt)->where('tasks.ulid', '<', $ulid)))));
            }

            return PageCursor::page($query, $perPage, self::NEWEST_SCOPE, null,
                fn (Task $task) => [(string) $task->standing_band, (string) $task->getRawOriginal('created_at'), $task->ulid]);
        }

        $query->orderBy('distance_m')->orderBy('tasks.ulid');

        if ($cursor !== null) {
            [$band, $distance, $ulid] = PageCursor::decode($cursor, self::NEAREST_SCOPE, null, 3);
            $query->havingRaw(
                '(tasks.standing_band < ? OR (tasks.standing_band = ? AND (distance_m > ? OR (distance_m = ? AND tasks.ulid > ?))))',
                [$band, $band, $distance, $distance, $ulid],
            );
        }

        // The distance is kept and bound as a round-trip decimal string: PHP's string
        // cast and PDO turn floats into 14 digits, which skips or repeats ties at a page edge.
        return PageCursor::page($query, $perPage, self::NEAREST_SCOPE, null,
            fn (Task $task) => [(string) $task->standing_band, (string) json_encode((float) $task->getAttribute('distance_m')), $task->ulid]);
    }
}
