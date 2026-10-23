<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_locations', function (Blueprint $table) {
            $table->foreignId('task_id')->primary()->constrained('tasks')->restrictOnDelete();
            $table->geometry('location', subtype: 'point', srid: 4326);
            $table->string('landmark', 120)->nullable();
            $table->string('address_text', 200)->nullable();
            $table->geometry('start_location', subtype: 'point', srid: 4326)->nullable();
            $table->unsignedInteger('start_distance_m')->nullable();
            $table->geometry('proof_location', subtype: 'point', srid: 4326)->nullable();
            $table->unsignedInteger('proof_distance_m')->nullable();
            $table->timestamp('hidden_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_locations');
    }
};
