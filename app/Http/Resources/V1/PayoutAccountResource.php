<?php

namespace App\Http\Resources\V1;

use App\Models\PayoutAccount;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Never the full number or the account name (0009 D14).
 *
 * @property PayoutAccount $resource
 */
class PayoutAccountResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $account = $this->resource;

        return [
            'ulid' => $account->ulid,
            'channel' => $account->channel->value,
            'account_number_masked' => PayoutAccount::maskNumber($account->account_number),
            'is_default' => $account->is_default,
            'usable_from' => $account->created_at?->copy()->addHours((int) Settings::get('timers.payout_account_cooldown_hours'))->toIso8601ZuluString(),
            'created_at' => $account->created_at?->toIso8601ZuluString(),
        ];
    }
}
