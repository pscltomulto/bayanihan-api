<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_stats', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained('users')->restrictOnDelete();
            $table->decimal('rating_avg', 2, 1)->default(0.0);
            $table->unsignedInteger('rating_count')->default(0);
            $table->unsignedInteger('rating_sum')->default(0);
            $table->unsignedInteger('tasks_done')->default(0);
            $table->unsignedInteger('tasks_posted')->default(0);
            $table->unsignedInteger('tasks_cancelled')->default(0);
            $table->unsignedInteger('dropouts')->default(0);
            $table->unsignedInteger('disputes_opened')->default(0);
            $table->unsignedInteger('disputes_lost')->default(0);
            $table->unsignedInteger('reports_received')->default(0);
            $table->timestamp('last_completed_at')->nullable();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->index(['rating_avg', 'rating_count']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_stats');
    }
};
