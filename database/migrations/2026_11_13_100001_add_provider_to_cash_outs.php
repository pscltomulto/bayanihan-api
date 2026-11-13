<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_outs', function (Blueprint $table) {
            $table->string('provider', 16)->nullable()->after('net_amount');
        });

        // Only the fake gateway has ever sent a payout (golden rule 11).
        DB::table('cash_outs')->whereNull('provider')->update(['provider' => 'fake']);

        Schema::table('cash_outs', function (Blueprint $table) {
            $table->string('provider', 16)->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('cash_outs', function (Blueprint $table) {
            $table->dropColumn('provider');
        });
    }
};
