<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\ReadsViewerLocation;
use App\Models\Task;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class ShowTaskRequest extends FormRequest
{
    use ReadsViewerLocation;

    public function authorize(): Response
    {
        /** @var Task $task */
        $task = $this->route('task');

        return Gate::inspect('view', $task);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'lat' => ['nullable', 'required_with:lng', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'required_with:lat', 'numeric', 'between:-180,180'],
        ];
    }

    /**
     * Tells Scribe these rules are query parameters; the controller docblock
     * describes them.
     *
     * @return array<string, mixed>
     */
    public function queryParameters(): array
    {
        return [];
    }
}
