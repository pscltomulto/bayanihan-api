<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\IdType;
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
        ];
    }
}
