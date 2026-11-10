<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('adjustment_requests', function (Blueprint $table) {
            $table->id();
            $table->ulid()->unique();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->integer('amount');
            $table->string('reason', 255);
            $table->foreignId('requested_by')->constrained('admin_users')->restrictOnDelete();
            $table->string('status', 32);
            $table->foreignId('decided_by')->nullable()->constrained('admin_users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('idempotency_key', 89)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('adjustment_requests');
    }
};
