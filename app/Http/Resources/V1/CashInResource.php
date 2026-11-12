<?php

namespace App\Http\Resources\V1;

use App\Models\CashIn;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Never the provider ref or the request key.
 *
 * @property CashIn $resource
 */
class CashInResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $cashIn = $this->resource;

        return [
            'ulid' => $cashIn->ulid,
            'points' => $cashIn->points,
            'channel' => $cashIn->channel->value,
            'provider' => $cashIn->provider->value,
            'amount_charged_centavos' => $cashIn->amount_charged_centavos,
            'status' => $cashIn->status->value,
            'failure_reason' => $cashIn->failure_reason,
            'checkout_url' => $cashIn->checkout_url,
            'expires_at' => $cashIn->expires_at?->toIso8601ZuluString(),
            'paid_at' => $cashIn->paid_at?->toIso8601ZuluString(),
            'created_at' => $cashIn->created_at?->toIso8601ZuluString(),
        ];
    }
}
