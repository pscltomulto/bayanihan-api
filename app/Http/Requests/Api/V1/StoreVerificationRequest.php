<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\ConsentKind;
use App\Enums\IdType;
use App\Services\ConsentService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreVerificationRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'id_type' => ['required', Rule::enum(IdType::class)],
            'id_image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'selfie' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'id_consent_version' => ['required', 'string', Rule::in([ConsentService::version(ConsentKind::IdImages)])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'id_consent_version.required' => 'The ID consent is required.',
            'id_consent_version.in' => 'The ID consent has been updated. Reload and read it again.',
        ];
    }
}
