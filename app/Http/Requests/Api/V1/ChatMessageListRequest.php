<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\HasQueryParameters;
use App\Models\Task;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class ChatMessageListRequest extends FormRequest
{
    use HasQueryParameters;

    public function authorize(): Response
    {
        /** @var Task $task */
        $task = $this->route('task');

        return Gate::inspect('chat', $task);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'per_page' => ['nullable', 'integer', 'between:1,50'],
            'cursor' => ['nullable', 'string', 'max:512'],
        ];
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? 30);
    }

    public function cursor(): ?string
    {
        return $this->validated('cursor');
    }
}
