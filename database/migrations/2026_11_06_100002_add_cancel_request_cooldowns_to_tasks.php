<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fix round 1 of Phase 7: until when each side of the current pairing may
 * not ask to cancel again after its request was withdrawn or declined.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->timestamp('poster_cancel_cooldown_until')->nullable()->after('cancel_requested_at');
            $table->timestamp('worker_cancel_cooldown_until')->nullable()->after('poster_cancel_cooldown_until');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn(['poster_cancel_cooldown_until', 'worker_cancel_cooldown_until']);
        });
    }
};
