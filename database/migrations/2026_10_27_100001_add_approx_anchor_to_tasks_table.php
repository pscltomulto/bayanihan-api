<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the task's public point was freshly drawn for its own pin (decision
 * 0004, anchor reuse). Later tasks of the poster within 50 m reuse an anchor's
 * point and are not anchors themselves. Existing rows all drew their own point.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->boolean('approx_anchor')->default(false)->after('approx_location');
        });

        DB::table('tasks')->update(['approx_anchor' => true]);
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn('approx_anchor');
        });
    }
};
