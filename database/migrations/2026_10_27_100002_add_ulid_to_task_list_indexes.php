<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The task lists page on (created_at, ulid) (decision 0004, cursors), so ulid
 * ends each list index and newest-first reads need no filesort. The new
 * indexes are created before the old ones are dropped, so the poster_id
 * foreign key always has an index.
 */
return new class extends Migration
{
    private const INDEXES = [
        ['status', 'moderation', 'created_at'],
        ['status', 'moderation', 'category_id', 'created_at'],
        ['status', 'moderation', 'barangay_id', 'created_at'],
        ['poster_id', 'created_at'],
    ];

    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            foreach (self::INDEXES as $columns) {
                $table->index([...$columns, 'ulid']);
            }
        });

        Schema::table('tasks', function (Blueprint $table) {
            foreach (self::INDEXES as $columns) {
                $table->dropIndex($columns);
            }
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            foreach (self::INDEXES as $columns) {
                $table->index($columns);
            }
        });

        Schema::table('tasks', function (Blueprint $table) {
            foreach (self::INDEXES as $columns) {
                $table->dropIndex([...$columns, 'ulid']);
            }
        });
    }
};
