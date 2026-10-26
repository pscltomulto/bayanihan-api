<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\HasQueryParameters;
use App\Http\Requests\Api\V1\Concerns\PagesTaskLists;
use App\Http\Requests\Api\V1\Concerns\ReadsViewerLocation;
use App\Queries\TaskFeedQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Feed filters (decision 0004 #12). The location is used for this request only
 * and never stored.
 */
class TaskFeedRequest extends FormRequest
{
    use HasQueryParameters;
    use PagesTaskLists;
    use ReadsViewerLocation;

    public const RADII_KM = [1, 3, 5, 10];

    public const DEFAULT_RADIUS_KM = 5;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'lat' => ['nullable', 'required_with:lng,radius_km', 'required_if:sort,'.TaskFeedQuery::SORT_NEAREST, 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'required_with:lat', 'numeric', 'between:-180,180'],
            'radius_km' => ['nullable', 'integer', Rule::in(self::RADII_KM)],
            'sort' => ['nullable', Rule::in([TaskFeedQuery::SORT_NEAREST, TaskFeedQuery::SORT_NEWEST])],
            'category' => ['nullable', 'string', Rule::exists('categories', 'key')->where('active', true)],
            'barangay' => ['nullable', 'string', Rule::exists('barangays', 'key')],
            'min_points' => ['nullable', 'integer', 'min:0'],
        ] + $this->pagingRules();
    }

    public function radiusMeters(): ?int
    {
        return $this->origin() === null ? null : (int) ($this->validated('radius_km') ?? self::DEFAULT_RADIUS_KM) * 1000;
    }

    public function sort(): string
    {
        return $this->validated('sort') ?? ($this->origin() === null ? TaskFeedQuery::SORT_NEWEST : TaskFeedQuery::SORT_NEAREST);
    }
}
