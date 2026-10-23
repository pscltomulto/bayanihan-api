<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->ulid()->unique();
            $table->string('phone', 16)->unique();
            $table->timestamp('phone_verified_at')->nullable();
            $table->string('display_name', 40)->nullable();
            $table->string('photo_path')->nullable();
            $table->foreignId('barangay_id')->nullable()->index()->constrained('barangays')->restrictOnDelete();
            $table->string('bio', 300)->nullable();
            $table->string('language', 5)->default('fil');
            $table->unsignedTinyInteger('tier')->default(0);
            $table->string('legal_name', 120)->nullable();
            $table->date('birth_date')->nullable();
            $table->string('status', 32)->index();
            $table->string('suspended_reason')->nullable();
            $table->timestamp('last_active_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
