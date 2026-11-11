<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Owner decision O4: a reviewed pair can be flagged again, so dedupe_key is
| no longer unique; open_key (dedupe_key while the flag is open, else null)
| is, which allows at most one open flag per pair.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fraud_flags', function (Blueprint $table) {
            $table->dropUnique(['dedupe_key']);
            $table->index('dedupe_key');
            $table->string('open_key', 100)->nullable()->virtualAs("CASE WHEN status = 'open' THEN dedupe_key END")->after('dedupe_key');
            $table->unique('open_key');
        });
    }

    public function down(): void
    {
        Schema::table('fraud_flags', function (Blueprint $table) {
            $table->dropUnique(['open_key']);
            $table->dropColumn('open_key');
            $table->dropIndex(['dedupe_key']);
            $table->unique('dedupe_key');
        });
    }
};
