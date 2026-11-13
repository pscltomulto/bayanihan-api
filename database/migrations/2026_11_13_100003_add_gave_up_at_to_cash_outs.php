<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_outs', function (Blueprint $table) {
            $table->timestamp('gave_up_at')->nullable()->after('outcome_unknown');
        });
    }

    public function down(): void
    {
        Schema::table('cash_outs', function (Blueprint $table) {
            $table->dropColumn('gave_up_at');
        });
    }
};
