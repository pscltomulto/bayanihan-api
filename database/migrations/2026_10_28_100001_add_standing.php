<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Standing (decision 0005): the score on user_stats, the poster's band on each
 * task, and feed indexes with the band right after status and moderation. The
 * band is backfilled as 2 (every existing user is at 100) and then loses its
 * default, so every insert must choose one. The names are explicit because the
 * generated ones exceed MySQL's 64 characters.
 */
return new class extends Migration
{
    private const FEED_INDEXES = [
        'tasks_feed_band_index' => [],
        'tasks_feed_category_band_index' => ['category_id'],
        'tasks_feed_barangay_band_index' => ['barangay_id'],
    ];

    public function up(): void
    {
        Schema::table('user_stats', function (Blueprint $table) {
            $table->unsignedTinyInteger('standing')->default(100)->after('last_completed_at');
            $table->index('standing');
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->unsignedTinyInteger('standing_band')->default(2)->after('moderation');
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->unsignedTinyInteger('standing_band')->change();

            foreach (self::FEED_INDEXES as $name => $filter) {
                $table->index(['status', 'moderation', ...$filter, 'standing_band', 'created_at', 'ulid'], $name);
            }
        });

        Schema::table('tasks', function (Blueprint $table) {
            foreach (self::FEED_INDEXES as $filter) {
                $table->dropIndex(['status', 'moderation', ...$filter, 'created_at', 'ulid']);
            }
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            foreach (self::FEED_INDEXES as $filter) {
                $table->index(['status', 'moderation', ...$filter, 'created_at', 'ulid']);
            }
        });

        Schema::table('tasks', function (Blueprint $table) {
            foreach (array_keys(self::FEED_INDEXES) as $name) {
                $table->dropIndex($name);
            }

            $table->dropColumn('standing_band');
        });

        Schema::table('user_stats', function (Blueprint $table) {
            $table->dropIndex(['standing']);
            $table->dropColumn('standing');
        });
    }
};
