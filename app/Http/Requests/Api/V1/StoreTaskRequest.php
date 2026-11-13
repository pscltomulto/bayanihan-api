<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\LocationSource;
use App\Http\Requests\Api\V1\Concerns\ChecksFreeText;
use App\Http\Requests\Api\V1\Concerns\ChecksIdempotencyKey;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Shape only. The points range, deadline window, tier and limits are checked
 * by TaskService::create under the poster lock, in the documented order.
 */
class StoreTaskRequest extends FormRequest
{
    use ChecksFreeText;
    use ChecksIdempotencyKey;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $text = $this->textRules();

        return [
            'title' => ['required', 'string', ...$text, 'min:5', 'max:60'],
            'description' => ['required', 'string', ...$text, 'min:20', 'max:1000'],
            'category' => ['required', 'string', Rule::exists('categories', 'key')->where('active', true)],
            'points' => ['required', 'integer'],
            'deadline_at' => ['required', 'date_format:Y-m-d\TH:i:sp'],
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'location_source' => ['required', Rule::enum(LocationSource::class)],
            'landmark' => ['nullable', 'string', ...$text, 'max:120'],
            'address_text' => ['nullable', 'string', ...$text, 'max:200'],
            'barangay' => ['nullable', 'string', 'max:64'],
            'proof_photos_required' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'deadline_at.date_format' => 'The deadline must be an ISO 8601 date and time, e.g. 2026-10-28T09:00:00Z.',
        ] + $this->freeTextMessages();
    }
}
