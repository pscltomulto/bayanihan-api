<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('barangays', function (Blueprint $table) {
            $table->id();
            $table->string('municipality', 40);
            $table->string('key', 40);
            $table->string('name', 60);
            $table->geometry('center', subtype: 'point', srid: 4326);
            $table->unsignedInteger('radius_m');
            $table->boolean('active')->default(true);

            $table->unique(['municipality', 'key']);
            $table->spatialIndex('center');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('barangays');
    }
};
