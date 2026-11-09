<?php

namespace App\Http\Requests\Admin;

use App\Enums\VerificationRejectReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RejectVerificationRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'verification_id' => ['sometimes', 'integer'],
            'reason' => ['required', Rule::enum(VerificationRejectReason::class)],
        ];
    }
}
