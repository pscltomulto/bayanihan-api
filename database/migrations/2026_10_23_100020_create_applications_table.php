<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('applications', function (Blueprint $table) {
            $table->id();
            $table->ulid()->unique();
            $table->foreignId('task_id')->constrained('tasks')->restrictOnDelete();
            $table->foreignId('worker_id')->constrained('users')->restrictOnDelete();
            $table->string('note', 300)->nullable();
            $table->timestamp('earliest_start_at');
            $table->unsignedInteger('distance_m')->nullable();
            $table->unsignedInteger('category_done')->default(0);
            $table->unsignedTinyInteger('match_score')->default(0);
            $table->boolean('shortlisted')->default(false);
            $table->unsignedTinyInteger('poster_questions')->default(0);
            $table->unsignedTinyInteger('worker_questions')->default(0);
            $table->string('status', 32);
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique(['task_id', 'worker_id']);
            $table->index(['task_id', 'status', 'match_score']);
            $table->index(['task_id', 'status', 'distance_m']);
            $table->index(['task_id', 'status', 'earliest_start_at']);
            $table->index(['worker_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('applications');
    }
};
