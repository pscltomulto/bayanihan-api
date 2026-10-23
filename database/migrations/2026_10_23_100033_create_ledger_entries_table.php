<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->char('group_ulid', 26)->index();
            $table->foreignId('wallet_user_id')->constrained('wallets', 'user_id')->restrictOnDelete();
            $table->string('type', 32);
            $table->string('bucket', 16);
            $table->integer('amount');
            $table->unsignedInteger('balance_after');
            $table->foreignId('task_id')->nullable()->index()->constrained('tasks')->restrictOnDelete();
            $table->foreignId('cash_in_id')->nullable()->constrained('cash_ins')->restrictOnDelete();
            $table->foreignId('cash_out_id')->nullable()->constrained('cash_outs')->restrictOnDelete();
            $table->foreignId('dispute_id')->nullable()->constrained('disputes')->restrictOnDelete();
            $table->foreignId('admin_user_id')->nullable()->constrained('admin_users')->restrictOnDelete();
            $table->string('reason')->nullable();
            $table->string('idempotency_key', 100)->unique();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['wallet_user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
    }
};
