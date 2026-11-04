<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\ChecksFreeText;
use App\Http\Requests\Api\V1\Concerns\ReadsViewerLocation;
use App\Models\Task;
use App\Services\TaskService;
use App\Support\Settings;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Shape only; TaskService::submitProof checks the photo count again against
 * the task's choice under the task lock.
 */
class SubmitProofRequest extends FormRequest
{
    use ChecksFreeText;
    use ReadsViewerLocation;

    public function authorize(): Response
    {
        return Gate::inspect('submitProof', $this->task());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $task = $this->route('task');
        $required = $task instanceof Task && $task->proof_photos_required;

        return [
            'note' => ['nullable', 'string', ...$this->textRules(), 'max:'.TaskService::PROOF_NOTE_MAX],
            'lat' => ['nullable', 'required_with:lng', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'required_with:lat', 'numeric', 'between:-180,180'],
            'photos' => [Rule::requiredIf($required), 'array', 'min:'.($required ? 1 : 0), 'max:'.(int) Settings::get('limits.max_proof_photos')],
            'photos.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'photos.required' => 'This task needs at least one photo of the finished work.',
        ] + $this->freeTextMessages();
    }

    public function note(): ?string
    {
        $note = $this->validated('note');

        return $note === null ? null : (string) $note;
    }

    /**
     * @return list<UploadedFile>
     */
    public function photos(): array
    {
        return array_values(array_filter((array) $this->file('photos', []), fn ($file) => $file instanceof UploadedFile));
    }

    private function task(): Task
    {
        /** @var Task $task */
        $task = $this->route('task');

        return $task;
    }
}
