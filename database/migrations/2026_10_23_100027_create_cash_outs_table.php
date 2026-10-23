<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_outs', function (Blueprint $table) {
            $table->id();
            $table->ulid()->unique();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('payout_account_id')->constrained('payout_accounts')->restrictOnDelete();
            $table->string('channel', 16);
            $table->string('account_number', 16);
            $table->string('account_name', 120);
            $table->unsignedInteger('points');
            $table->unsignedInteger('fee');
            $table->unsignedInteger('net_amount');
            $table->string('provider_ref', 100)->nullable()->unique();
            $table->string('status', 32);
            $table->string('failure_reason')->nullable();
            $table->unsignedTinyInteger('retry_count')->default(0);
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_outs');
    }
};
