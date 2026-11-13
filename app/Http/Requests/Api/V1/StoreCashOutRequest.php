<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\ChecksIdempotencyKey;
use App\Support\Settings;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Shape and the per-cash-out range. Tier, the payout account and the daily
 * count are checked by CashOutService::request under the user lock.
 */
class StoreCashOutRequest extends FormRequest
{
    use ChecksIdempotencyKey;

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

    public function points(): int
    {
        return (int) $this->validated('points');
    }

    public function payoutAccount(): string
    {
        return strtolower((string) $this->validated('payout_account'));
    }
}
