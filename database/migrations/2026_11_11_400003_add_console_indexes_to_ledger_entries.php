<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->index(['created_at', 'type']);
            $table->index(['wallet_user_id', 'group_ulid']);
        });
    }

    public function down(): void
    {
        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->dropIndex(['created_at', 'type']);
            $table->dropIndex(['wallet_user_id', 'group_ulid']);
        });
    }
};
