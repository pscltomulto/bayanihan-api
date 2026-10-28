<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\ChecksFreeText;
use App\Http\Requests\Api\V1\Concerns\ReadsViewerLocation;
use App\Models\Task;
use App\Support\Settings;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;

/**
 * Shape only. The start time against the deadline, the cap and the task's
 * state are checked by ApplicationService::apply under the task lock.
 */
class StoreApplicationRequest extends FormRequest
{
    use ChecksFreeText, ReadsViewerLocation;

    public function authorize(): Response
    {
        /** @var Task $task */
        $task = $this->route('task');

        return Gate::inspect('apply', $task);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'earliest_start_at' => ['required', 'string', 'date_format:Y-m-d\TH:i:sp'],
            'note' => ['nullable', 'string', ...$this->textRules(), 'max:300'],
            'lat' => ['nullable', 'required_with:lng', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'required_with:lat', 'numeric', 'between:-180,180'],
            'photos' => ['nullable', 'array', 'list', 'max:'.(int) Settings::get('limits.max_application_photos')],
            'photos.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            '*.not_regex' => 'Remove the invisible characters (zero-width spaces, direction controls) from the :attribute.',
            'earliest_start_at.date_format' => 'The start time must be an ISO 8601 date and time, e.g. 2026-10-28T09:00:00Z.',
        ];
    }

    /**
     * @return list<UploadedFile>
     */
    public function photos(): array
    {
        return array_values((array) $this->file('photos', []));
    }
}
