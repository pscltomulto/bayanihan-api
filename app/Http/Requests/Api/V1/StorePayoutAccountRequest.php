<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\PayoutChannel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePayoutAccountRequest extends FormRequest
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
            'channel' => ['required', 'string', Rule::enum(PayoutChannel::class)],
            'account_number' => ['required', 'string', 'regex:/^09\d{9}$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['account_number.regex' => 'Enter the mobile number as 11 digits starting with 09.'];
    }

    public function channel(): PayoutChannel
    {
        return PayoutChannel::from((string) $this->validated('channel'));
    }

    public function accountNumber(): string
    {
        return (string) $this->validated('account_number');
    }
}
