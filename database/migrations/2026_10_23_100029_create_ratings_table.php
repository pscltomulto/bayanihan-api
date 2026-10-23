<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ratings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('tasks')->restrictOnDelete();
            $table->foreignId('from_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('to_user_id')->constrained('users')->restrictOnDelete();
            $table->string('role_of_rated', 16);
            $table->unsignedTinyInteger('stars');
            $table->string('comment', 300)->nullable();
            $table->boolean('visible')->default(false);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['task_id', 'from_user_id']);
            $table->index(['to_user_id', 'visible', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ratings');
    }
};
