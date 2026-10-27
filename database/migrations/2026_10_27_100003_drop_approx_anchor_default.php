<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * No default for tasks.approx_anchor: every insert must say whether its public
 * point was drawn for its own pin (decision 0004, anchor reuse).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->boolean('approx_anchor')->change();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->boolean('approx_anchor')->default(false)->change();
        });
    }
};
