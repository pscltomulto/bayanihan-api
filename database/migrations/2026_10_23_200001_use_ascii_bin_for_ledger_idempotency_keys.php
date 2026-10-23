<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Idempotency keys are lowercase [a-z0-9:_-] (WalletService) and compared
 * byte for byte: ascii_bin, so 'K:1' and 'k:1' can never be the same key.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE ledger_entries MODIFY idempotency_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE ledger_entries MODIFY idempotency_key VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci NOT NULL');
    }
};
