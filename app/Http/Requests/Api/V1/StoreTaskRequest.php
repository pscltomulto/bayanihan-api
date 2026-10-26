<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\LocationSource;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Shape only. The points range, deadline window, tier and limits are checked
 * by TaskService::create under the poster lock, in the documented order.
 */
class StoreTaskRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'not_regex:/\p{Cf}/u', 'min:5', 'max:60'],
            'description' => ['required', 'string', 'not_regex:/\p{Cf}/u', 'min:20', 'max:1000'],
            'category' => ['required', 'string', Rule::exists('categories', 'key')->where('active', true)],
            'points' => ['required', 'integer'],
            'deadline_at' => ['required', 'date_format:Y-m-d\TH:i:sp'],
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'location_source' => ['required', Rule::enum(LocationSource::class)],
            'landmark' => ['nullable', 'string', 'not_regex:/\p{Cf}/u', 'max:120'],
            'address_text' => ['nullable', 'string', 'not_regex:/\p{Cf}/u', 'max:200'],
            'barangay' => ['nullable', 'string', 'max:64'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'title.not_regex' => 'Remove the invisible characters from the title.',
            'description.not_regex' => 'Remove the invisible characters from the description.',
            'landmark.not_regex' => 'Remove the invisible characters from the landmark.',
            'address_text.not_regex' => 'Remove the invisible characters from the address.',
            'deadline_at.date_format' => 'The deadline must be an ISO 8601 date and time, e.g. 2026-10-28T09:00:00Z.',
        ];
    }

    /**
     * The Idempotency-Key header is checked here rather than in rules() so it is
     * never mistaken for a body field (errors go under idempotency_key).
     *
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $key = $this->header('Idempotency-Key');

            if (! is_string($key) || preg_match('/^[A-Za-z0-9_-]{8,64}$/', $key) !== 1) {
                $validator->errors()->add('idempotency_key', 'Send an Idempotency-Key header of 8 to 64 letters, digits, dashes or underscores.');
            }
        }];
    }

    public function idempotencyKey(): string
    {
        return (string) $this->header('Idempotency-Key');
    }
}
