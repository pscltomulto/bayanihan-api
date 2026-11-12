<?php

namespace App\Http\Requests\Api\V1;

use App\Support\Settings;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Shape and the per-cash-out range. Tier, the payout account and the daily
 * count are checked by CashOutService::request under the user lock.
 */
class StoreCashOutRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $min = (int) Settings::get('fees.cash_out_min');
        $max = (int) Settings::get('limits.cash_out_max');

        return [
            'points' => ['required', 'integer', "min:{$min}", "max:{$max}"],
            'payout_account' => ['required', 'string', 'ulid'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['payout_account.ulid' => 'Choose one of your payout accounts.'];
    }

    /**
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

    public function points(): int
    {
        return (int) $this->validated('points');
    }

    public function payoutAccount(): string
    {
        return strtolower((string) $this->validated('payout_account'));
    }

    public function idempotencyKey(): string
    {
        return (string) $this->header('Idempotency-Key');
    }
}
