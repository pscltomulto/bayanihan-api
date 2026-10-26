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
 * nearest pages on (distance_m, ulid) ascending, newest on (created_at, ulid)
 * descending, both with PageCursor.
 */
class TaskFeedQuery
{
    public const SORT_NEAREST = 'nearest';

    public const SORT_NEWEST = 'newest';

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
        $query = $this->builder()->with(self::RELATIONS);

        if ($this->sort === self::SORT_NEWEST) {
            return PageCursor::newestPage($query, $perPage, $cursor, 'feed.newest', null);
        }

        $query->orderBy('distance_m')->orderBy('tasks.ulid');

        if ($cursor !== null) {
            [$distance, $ulid] = PageCursor::decode($cursor, 'feed.nearest', null, 2);
            $query->havingRaw('(distance_m > ? OR (distance_m = ? AND tasks.ulid > ?))', [$distance, $distance, $ulid]);
        }

        // The distance is kept and bound as a round-trip decimal string: PHP's string
        // cast and PDO turn floats into 14 digits, which skips or repeats ties at a page edge.
        return PageCursor::page($query, $perPage, 'feed.nearest', null,
            fn (Task $task) => [(string) json_encode((float) $task->getAttribute('distance_m')), $task->ulid]);
    }
}
