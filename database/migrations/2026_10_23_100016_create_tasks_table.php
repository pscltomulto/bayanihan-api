<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->ulid()->unique();
            $table->foreignId('poster_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('worker_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('category_id')->constrained('categories')->restrictOnDelete();
            $table->foreignId('barangay_id')->constrained('barangays')->restrictOnDelete();
            $table->string('title', 60);
            $table->text('description');
            $table->unsignedInteger('points');
            $table->unsignedInteger('fee');
            $table->geometry('approx_location', subtype: 'point', srid: 4326);
            $table->string('location_source', 16);
            $table->boolean('checkin_flag')->default(false);
            $table->timestamp('deadline_at');
            $table->string('status', 32);
            $table->string('cancel_reason', 32)->nullable();
            $table->unsignedSmallInteger('applicant_count')->default(0);
            $table->unsignedTinyInteger('shortlist_count')->default(0);
            $table->boolean('applications_open')->default(true);
            $table->string('applications_closed_reason', 32)->nullable();
            $table->timestamp('first_applicant_at')->nullable();
            $table->unsignedTinyInteger('reopen_count')->default(0);
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('proof_submitted_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('auto_release_at')->nullable();
            $table->string('completed_by', 16)->nullable();
            $table->string('proof_note', 300)->nullable();
            $table->string('moderation', 16)->default('clean');
            $table->unsignedSmallInteger('report_count')->default(0);
            $table->boolean('poster_rated')->default(false);
            $table->boolean('worker_rated')->default(false);
            $table->unsignedInteger('version')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'moderation', 'created_at']);
            $table->index(['status', 'moderation', 'category_id', 'created_at']);
            $table->index(['status', 'moderation', 'barangay_id', 'created_at']);
            $table->index(['poster_id', 'created_at']);
            $table->index(['worker_id', 'status']);
            $table->index(['status', 'auto_release_at']);
            $table->index(['status', 'deadline_at']);
            $table->spatialIndex('approx_location');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tasks');
    }
};
