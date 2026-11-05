<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\DisputeReason;
use App\Http\Requests\Api\V1\Concerns\ChecksFreeText;
use App\Models\Task;
use App\Services\DisputeService;
use App\Support\Settings;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreDisputeRequest extends FormRequest
{
    use ChecksFreeText;

    public function authorize(): Response
    {
        /** @var Task $task */
        $task = $this->route('task');

        return Gate::inspect('dispute', $task);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', Rule::enum(DisputeReason::class)],
            'statement' => ['required', 'string', ...$this->textRules(), 'min:10', 'max:'.DisputeService::STATEMENT_MAX],
            'photos' => ['nullable', 'array', 'max:'.(int) Settings::get('limits.max_dispute_photos')],
            'photos.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->freeTextMessages();
    }

    public function reason(): DisputeReason
    {
        return DisputeReason::from((string) $this->validated('reason'));
    }

    public function statement(): string
    {
        return (string) $this->validated('statement');
    }

    /**
     * @return list<UploadedFile>
     */
    public function photos(): array
    {
        return array_values(array_filter((array) $this->file('photos', []), fn ($file) => $file instanceof UploadedFile));
    }
}
