<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Phase 7 (decision 0007): ulids for ratings and dispute evidence (both leave
 * the server), the reveal-job and report-target indexes, and the pending
 * mutual-cancel request on tasks.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['ratings', 'dispute_evidence'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->char('ulid', 26)->nullable()->after('id');
            });

            DB::table($table)->whereNull('ulid')->orderBy('id')->select('id')->each(function (object $row) use ($table) {
                DB::table($table)->where('id', $row->id)->update(['ulid' => Str::lower((string) Str::ulid())]);
            });

            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->char('ulid', 26)->nullable(false)->change();
                $blueprint->unique('ulid');
            });
        }

        Schema::table('ratings', function (Blueprint $table) {
            $table->index(['visible', 'task_id'], 'ratings_visible_task_index');
        });

        Schema::table('dispute_evidence', function (Blueprint $table) {
            $table->index(['dispute_id', 'user_id']);
        });

        Schema::table('reports', function (Blueprint $table) {
            $table->index(['reportable_type', 'reportable_id', 'status'], 'reports_target_index');
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->foreignId('cancel_requested_by')->nullable()->after('cancelled_at')->constrained('users')->restrictOnDelete();
            $table->timestamp('cancel_requested_at')->nullable()->after('cancel_requested_by');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropForeign(['cancel_requested_by']);
            $table->dropColumn(['cancel_requested_by', 'cancel_requested_at']);
        });

        Schema::table('reports', function (Blueprint $table) {
            $table->dropIndex('reports_target_index');
        });

        // MySQL dropped the foreign key's own dispute_id index when the composite one took over.
        Schema::table('dispute_evidence', function (Blueprint $table) {
            $table->index('dispute_id', 'dispute_evidence_dispute_id_foreign');
            $table->dropIndex(['dispute_id', 'user_id']);
            $table->dropUnique(['ulid']);
            $table->dropColumn('ulid');
        });

        Schema::table('ratings', function (Blueprint $table) {
            $table->dropIndex('ratings_visible_task_index');
            $table->dropUnique(['ulid']);
            $table->dropColumn('ulid');
        });
    }
};
