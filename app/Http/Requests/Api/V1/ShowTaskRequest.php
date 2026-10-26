<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Task;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use MatanYadaev\EloquentSpatial\Objects\Point;

class ShowTaskRequest extends FormRequest
{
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
     * The viewer's position for distance_km, when sent. Never stored.
     */
    public function origin(): ?Point
    {
        $lat = $this->validated('lat');
        $lng = $this->validated('lng');

        return $lat === null || $lng === null ? null : new Point((float) $lat, (float) $lng, 4326);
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
