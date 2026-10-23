<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('moderation_words', function (Blueprint $table) {
            $table->id();
            $table->string('word', 80);
            $table->string('language', 8);
            $table->string('action', 16);
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique(['word', 'language']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('moderation_words');
    }
};
