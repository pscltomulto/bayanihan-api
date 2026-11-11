<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fraud_flags', function (Blueprint $table) {
            $table->id();
            $table->ulid()->unique();
            $table->string('kind', 32);
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('other_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->json('details');
            $table->string('status', 32);
            $table->foreignId('reviewed_by')->nullable()->constrained('admin_users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('dedupe_key', 100)->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fraud_flags');
    }
};
