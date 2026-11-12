<?php

namespace App\Http\Resources\V1;

use App\Queries\WalletHistoryQuery;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One group of the user's own history. amount is the net change of their
 * available points; an adjustment carries no staff member or reason (Q15).
 *
 * @phpstan-import-type HistoryItem from WalletHistoryQuery
 *
 * @property HistoryItem $resource
 */
class WalletHistoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $item = $this->resource;

        return [
            'group_ulid' => $item['group_ulid'],
            'kind' => $item['kind'],
            'amount' => $item['buckets']['available'],
            'buckets' => $item['buckets'],
            'task' => $item['task'] === null ? null : ['ulid' => $item['task']->ulid, 'title' => $item['task']->title],
            'cash_in' => $item['cash_in'] === null ? null : ['ulid' => $item['cash_in']->ulid],
            'cash_out' => $item['cash_out'] === null ? null : ['ulid' => $item['cash_out']->ulid],
            'created_at' => $item['created_at']->toIso8601ZuluString(),
        ];
    }
}
