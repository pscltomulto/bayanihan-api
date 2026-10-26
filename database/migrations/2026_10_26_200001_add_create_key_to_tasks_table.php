<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Idempotency-Key of the POST /tasks request that created the task
 * (decision 0004 #1). Unique per poster, so a retried post finds its task.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->string('create_key', 64)->nullable()->after('version');
            $table->unique(['poster_id', 'create_key']);
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropUnique(['poster_id', 'create_key']);
            $table->dropColumn('create_key');
        });
    }
};
