<?php

namespace App\Http\Resources\V1;

use App\Enums\CashOutStatus;
use App\Models\CashOut;
use App\Models\PayoutAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Never the full number, the account name, the request key or the provider
 * ref. A held cash-out is shown as processing: the user is not told it is
 * under review (0009 Q7).
 *
 * @property CashOut $resource
 */
class CashOutResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $cashOut = $this->resource;

        return [
            'ulid' => $cashOut->ulid,
            'points' => $cashOut->points,
            'fee' => $cashOut->fee,
            'net_amount' => $cashOut->net_amount,
            'channel' => $cashOut->channel->value,
            'account_number_masked' => PayoutAccount::maskNumber($cashOut->account_number),
            'status' => match ($cashOut->status) {
                CashOutStatus::Held => CashOutStatus::Processing->value,
                CashOutStatus::Reversed => 'refunded',
                default => $cashOut->status->value,
            },
            'failure_reason' => $cashOut->failure_reason,
            'paid_at' => $cashOut->paid_at?->toIso8601ZuluString(),
            'created_at' => $cashOut->created_at?->toIso8601ZuluString(),
        ];
    }
}
