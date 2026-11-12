<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\PayoutChannel;
use App\Support\Settings;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Shape and the per-cash-in range. Tier, status and the daily and pending caps
 * are checked by CashInService::create under the user lock.
 */
class StoreCashInRequest extends FormRequest
{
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

    public function channel(): PayoutChannel
    {
        return PayoutChannel::from((string) $this->validated('channel'));
    }

    public function idempotencyKey(): string
    {
        return (string) $this->header('Idempotency-Key');
    }
}
