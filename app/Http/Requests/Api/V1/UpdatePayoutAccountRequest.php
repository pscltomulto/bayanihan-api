<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Only making an account the default; a new number is a delete and an add (Q9).
 */
class UpdatePayoutAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'is_default' => ['required', 'boolean', 'accepted'],
        ];
    }
}
