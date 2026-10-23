<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('disputes', function (Blueprint $table) {
            $table->id();
            $table->ulid()->unique();
            $table->foreignId('task_id')->index()->constrained('tasks')->restrictOnDelete();
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $table->string('reason', 32);
            $table->text('statement_poster')->nullable();
            $table->text('statement_worker')->nullable();
            $table->string('status', 32);
            $table->timestamp('response_due_at');
            $table->timestamp('decision_due_at');
            $table->string('outcome', 32)->nullable();
            $table->unsignedInteger('worker_share')->nullable();
            $table->foreignId('admin_user_id')->nullable()->constrained('admin_users')->restrictOnDelete();
            $table->text('admin_note')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->index(['status', 'decision_due_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('disputes');
    }
};
