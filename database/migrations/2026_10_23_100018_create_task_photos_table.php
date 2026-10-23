<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('tasks')->restrictOnDelete();
            $table->string('kind', 16);
            $table->string('path');
            $table->unsignedTinyInteger('sort')->default(0);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['task_id', 'kind', 'sort']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_photos');
    }
};
