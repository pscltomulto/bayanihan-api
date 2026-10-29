<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Closing applications is one-way (decision 0005 #25). Accept overwrites the
 * closed reason with "accepted", so the poster's close is kept here for the
 * reopen after a dropout.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->boolean('applications_closed_by_poster')->default(false)->after('applications_closed_reason');
        });

        DB::table('tasks')->where('applications_closed_reason', 'poster_closed')->update(['applications_closed_by_poster' => true]);
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn('applications_closed_by_poster');
        });
    }
};
