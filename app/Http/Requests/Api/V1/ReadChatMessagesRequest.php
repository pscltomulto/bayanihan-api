<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Task;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class ReadChatMessagesRequest extends FormRequest
{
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
            'up_to' => ['nullable', 'string', 'max:26'],
        ];
    }

    public function upTo(): ?string
    {
        return $this->validated('up_to');
    }
}
