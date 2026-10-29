<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * /me/applications pages on (created_at, ulid), like the task lists (decision
 * 0004, fix round 2). The new index is created before the old one is dropped,
 * so the worker_id foreign key always has an index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->index(['worker_id', 'created_at', 'ulid']);
        });

        Schema::table('applications', function (Blueprint $table) {
            $table->dropIndex(['worker_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->index(['worker_id', 'created_at']);
        });

        Schema::table('applications', function (Blueprint $table) {
            $table->dropIndex(['worker_id', 'created_at', 'ulid']);
        });
    }
};
