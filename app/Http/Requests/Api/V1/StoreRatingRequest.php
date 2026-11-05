<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\ChecksFreeText;
use App\Models\Task;
use App\Services\RatingService;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class StoreRatingRequest extends FormRequest
{
    use ChecksFreeText;

    public function authorize(): Response
    {
        /** @var Task $task */
        $task = $this->route('task');

        return Gate::inspect('rate', $task);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'stars' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', ...$this->textRules(), 'max:'.RatingService::COMMENT_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->freeTextMessages();
    }

    public function stars(): int
    {
        return (int) $this->validated('stars');
    }

    public function comment(): ?string
    {
        $comment = $this->validated('comment');

        return $comment === null ? null : (string) $comment;
    }
}
