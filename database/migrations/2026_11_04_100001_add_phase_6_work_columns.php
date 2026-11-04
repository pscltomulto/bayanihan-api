<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Phase 6 (decision 0006): the poster's proof photo choice (backfilled true,
 * then the default is dropped so every insert chooses), the reminder stamps,
 * the chat message ulid and pairing worker, the per-user notification indexes,
 * and a one-off tasks_posted backfill. Chat rows of a task without a worker
 * belong to no pairing and are deleted; none exist outside tests.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->boolean('proof_photos_required')->default(true)->after('proof_note');
            $table->timestamp('pick_reminded_at')->nullable()->after('auto_release_at');
            $table->timestamp('deadline_reminded_at')->nullable()->after('pick_reminded_at');
            $table->timestamp('auto_release_warned_at')->nullable()->after('deadline_reminded_at');
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->boolean('proof_photos_required')->change();
        });

        Schema::table('chat_messages', function (Blueprint $table) {
            $table->char('ulid', 26)->nullable()->after('id');
            $table->foreignId('worker_id')->nullable()->after('task_id');
        });

        DB::table('chat_messages')
            ->join('tasks', 'tasks.id', '=', 'chat_messages.task_id')
            ->update(['chat_messages.worker_id' => DB::raw('tasks.worker_id')]);
        DB::table('chat_messages')->whereNull('worker_id')->delete();

        DB::table('chat_messages')->whereNull('ulid')->orderBy('id')->select('id')->each(function (object $row) {
            DB::table('chat_messages')->where('id', $row->id)->update(['ulid' => (string) Str::ulid()]);
        });

        Schema::table('chat_messages', function (Blueprint $table) {
            $table->char('ulid', 26)->nullable(false)->change();
            $table->unsignedBigInteger('worker_id')->nullable(false)->change();
            $table->unique('ulid');
            $table->foreign('worker_id')->references('id')->on('users')->restrictOnDelete();
            $table->index(['task_id', 'worker_id', 'id']);
        });

        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropIndex(['task_id', 'id']);
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->index(['notifiable_type', 'notifiable_id', 'created_at', 'id'], 'notifications_notifiable_created_index');
            $table->index(['notifiable_type', 'notifiable_id', 'read_at'], 'notifications_notifiable_read_index');
        });

        DB::statement('UPDATE user_stats SET tasks_posted = (SELECT COUNT(*) FROM tasks WHERE tasks.poster_id = user_stats.user_id)');
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex('notifications_notifiable_created_index');
            $table->dropIndex('notifications_notifiable_read_index');
        });

        Schema::table('chat_messages', function (Blueprint $table) {
            $table->index(['task_id', 'id']);
        });

        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropForeign(['worker_id']);
            $table->dropIndex(['task_id', 'worker_id', 'id']);
            $table->dropUnique(['ulid']);
            $table->dropColumn(['ulid', 'worker_id']);
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn(['proof_photos_required', 'pick_reminded_at', 'deadline_reminded_at', 'auto_release_warned_at']);
        });
    }
};
