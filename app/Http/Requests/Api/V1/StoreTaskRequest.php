<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\LocationSource;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Shape only. The points range, deadline window, tier and limits are checked
 * by TaskService::create under the poster lock, in the documented order.
 */
class StoreTaskRequest extends FormRequest
{
    /**
     * The Idempotency-Key header is validated as idempotency_key.
     */
    protected function prepareForValidation(): void
    {
        $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{8,64}$/'],
            'title' => ['required', 'string', 'min:5', 'max:60'],
            'description' => ['required', 'string', 'min:20', 'max:1000'],
            'category' => ['required', 'string', Rule::exists('categories', 'key')->where('active', true)],
            'points' => ['required', 'integer'],
            'deadline_at' => ['required', 'date_format:Y-m-d\TH:i:sp'],
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'location_source' => ['required', Rule::enum(LocationSource::class)],
            'landmark' => ['nullable', 'string', 'max:120'],
            'address_text' => ['nullable', 'string', 'max:200'],
            'barangay' => ['nullable', 'string', 'max:64'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'idempotency_key.required' => 'Send an Idempotency-Key header.',
            'idempotency_key.regex' => 'The Idempotency-Key header must be 8 to 64 letters, digits, dashes or underscores.',
            'deadline_at.date_format' => 'The deadline must be an ISO 8601 date and time, e.g. 2026-10-28T09:00:00Z.',
        ];
    }
}
