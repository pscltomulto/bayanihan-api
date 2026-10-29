<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\HasQueryParameters;
use App\Models\Task;
use App\Queries\ApplicantListQuery;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ApplicantListRequest extends FormRequest
{
    use HasQueryParameters;

    public function authorize(): Response
    {
        /** @var Task $task */
        $task = $this->route('task');

        return Gate::inspect('viewApplications', $task);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'sort' => ['nullable', Rule::in(ApplicantListQuery::SORTS)],
            'status' => ['nullable', Rule::in(['active', 'all'])],
            'verified_only' => ['nullable', Rule::in(['1', '0', 'true', 'false'])],
            'min_rating' => ['nullable', 'integer', 'between:1,5'],
        ];
    }

    public function sort(): string
    {
        return $this->validated('sort') ?? ApplicantListQuery::DEFAULT_SORT;
    }

    public function applicantList(): ApplicantListQuery
    {
        /** @var Task $task */
        $task = $this->route('task');
        $minRating = $this->validated('min_rating');

        return new ApplicantListQuery(
            $task,
            $this->sort(),
            in_array($this->validated('verified_only'), ['1', 'true'], true),
            $minRating === null ? null : (int) $minRating,
            $this->validated('status') === 'all',
        );
    }
}
