<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('kind', 32);
            $table->string('version', 32);
            $table->foreignId('verification_id')->nullable()->constrained('verifications')->restrictOnDelete();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('accepted_at');

            $table->index(['user_id', 'kind', 'accepted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consents');
    }
};
