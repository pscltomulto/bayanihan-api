<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_released_workers', function (Blueprint $table) {
            $table->foreignId('task_id')->constrained('tasks')->restrictOnDelete();
            $table->foreignId('worker_id')->constrained('users')->restrictOnDelete();
            $table->string('reason')->nullable();
            $table->timestamp('released_at')->useCurrent();

            $table->primary(['task_id', 'worker_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_released_workers');
    }
};
