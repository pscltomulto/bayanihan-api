<?php

namespace App\Services;

use App\Models\LedgerEntry;
use Illuminate\Support\Collection;

/**
 * The result of one WalletService call: the ledger rows sharing one group_ulid.
 *
 * replayed = true means an earlier call with the same idempotency key already
 * wrote this group; entries are then the original rows, and callers can skip
 * their own side effects (notifications, status changes already made).
 */
final class LedgerGroup
{
    /**
     * @param  Collection<int, LedgerEntry>  $entries
     */
    public function __construct(
        public readonly string $groupUlid,
        public readonly Collection $entries,
        public readonly bool $replayed,
    ) {}
}
