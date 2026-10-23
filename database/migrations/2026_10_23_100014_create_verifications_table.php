<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->index()->constrained('users')->restrictOnDelete();
            $table->string('id_type', 32);
            $table->string('id_image_path')->nullable();
            $table->string('selfie_path')->nullable();
            $table->string('status', 32);
            $table->string('reject_reason', 32)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('admin_users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('images_purged_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('verifications');
    }
};
