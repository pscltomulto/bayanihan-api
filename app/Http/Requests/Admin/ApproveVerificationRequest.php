<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class ApproveVerificationRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'verification_id' => ['sometimes', 'integer'],
            'legal_name' => ['required', 'string', 'max:120'],
            'birth_date' => ['required', 'date_format:Y-m-d'],
        ];
    }
}
