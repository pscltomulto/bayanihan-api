<?php

namespace App\Http\Resources\V1;

use App\Models\Wallet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The caller's balances and what they may do with them now.
 *
 * @property Wallet $resource
 */
class WalletResource extends JsonResource
{
    /**
     * @param  array{allowed: bool, blocked_reason: string|null, min: int, max: int, left_today: int}  $cashIn
     * @param  array{allowed: bool, blocked_reason: string|null, min: int, max: int, fee: int, left_today: int}  $cashOut
     */
    public function __construct(Wallet $wallet, private readonly array $cashIn, private readonly array $cashOut)
    {
        parent::__construct($wallet);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'available' => $this->resource->available,
            'locked' => $this->resource->locked,
            'pending_cash_out' => $this->resource->pending_cash_out,
            'payments_live' => (bool) config('bayanihan.payments_live'),
            'cash_in' => $this->cashIn,
            'cash_out' => $this->cashOut,
        ];
    }
}
