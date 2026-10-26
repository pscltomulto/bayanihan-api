<?php

namespace App\Queries;

use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Support\Geo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * The public feed: open, clean, undeleted tasks before their deadline.
 *
 * With a location, MBRContains on a box around the circle uses the SPATIAL
 * index on approx_location, and ST_Distance_Sphere (same radius as Geo) trims
 * the corners and gives distance_m. It never touches task_locations.
 * nearest pages with a keyset cursor on (distance_m, id); newest with Laravel's
 * cursor on (created_at, id), both descending.
 */
class TaskFeedQuery
{
    public const SORT_NEAREST = 'nearest';

    public const SORT_NEWEST = 'newest';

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
        $with = ['category', 'barangay', 'poster.stats', 'photos'];

        if ($this->sort === self::SORT_NEWEST) {
            $page = $this->builder()->with($with)->orderByDesc('tasks.created_at')->orderByDesc('tasks.id')
                ->cursorPaginate($perPage, ['*'], 'cursor', $cursor);

            return [new Collection($page->items()), $page->nextCursor()?->encode()];
        }

        $query = $this->builder()->with($with)->orderBy('distance_m')->orderBy('tasks.id');

        if ($cursor !== null) {
            [$distance, $id] = $this->decodeNearestCursor($cursor);
            $query->havingRaw('(distance_m > ? OR (distance_m = ? AND tasks.id > ?))', [$distance, $distance, $id]);
        }

        $tasks = $query->limit($perPage + 1)->get();
        $next = null;

        if ($tasks->count() > $perPage) {
            $tasks = $tasks->take($perPage);
            /** @var Task $last */
            $last = $tasks->last();
            // The distance travels and is bound as a round-trip string: (string) and PDO
            // cast floats to 14 digits, which breaks ties at the page edge.
            $distance = (string) json_encode((float) $last->getAttribute('distance_m'));
            $next = rtrim(strtr(base64_encode((string) json_encode(['d' => $distance, 'id' => $last->id])), '+/', '-_'), '=');
        }

        return [$tasks->values(), $next];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function decodeNearestCursor(string $cursor): array
    {
        $decoded = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true);

        if (! is_array($decoded) || ! is_string($decoded['d'] ?? null) || ! is_numeric($decoded['d']) || ! is_int($decoded['id'] ?? null)) {
            throw ValidationException::withMessages(['cursor' => 'The cursor is not valid.']);
        }

        return [$decoded['d'], $decoded['id']];
    }
}
