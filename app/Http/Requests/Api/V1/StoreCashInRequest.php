<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\PayoutChannel;
use App\Http\Requests\Api\V1\Concerns\ChecksIdempotencyKey;
use App\Support\Settings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Shape and the per-cash-in range. Tier, status and the daily and pending caps
 * are checked by CashInService::create under the user lock.
 */
class StoreCashInRequest extends FormRequest
{
    use ChecksIdempotencyKey;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $min = (int) Settings::get('fees.cash_in_min');
        $max = (int) Settings::get('limits.cash_in_max');

        return [
            'points' => ['required', 'integer', "min:{$min}", "max:{$max}"],
            'channel' => ['required', 'string', Rule::enum(PayoutChannel::class)],
        ];
    }

    public function points(): int
    {
        return (int) $this->validated('points');
    }

    public function channel(): PayoutChannel
    {
        return PayoutChannel::from((string) $this->validated('channel'));
    }
}
