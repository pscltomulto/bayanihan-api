<?php

namespace App\Http\Requests\Admin;

use App\Services\WalletService;
use Illuminate\Foundation\Http\FormRequest;

class StoreAdjustmentRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $max = WalletService::MAX_ADJUSTMENT;

        return [
            'user' => ['required', 'string', 'size:26'],
            'amount' => ['required', 'integer', 'not_in:0', "between:-{$max},{$max}"],
            'reason' => ['required', 'string', 'max:255'],
            'idempotency_key' => ['required', 'string', 'max:89', 'regex:/\A[A-Za-z0-9:_-]+\z/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'amount.not_in' => 'The amount must not be zero.',
        ];
    }
}
