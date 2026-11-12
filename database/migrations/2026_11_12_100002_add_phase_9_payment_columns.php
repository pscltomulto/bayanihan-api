<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('reverify_required_at')->nullable()->after('last_active_at');
        });

        Schema::table('payout_accounts', function (Blueprint $table) {
            $table->ulid()->nullable()->after('id');
        });

        DB::table('payout_accounts')->whereNull('ulid')->orderBy('id')->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                DB::table('payout_accounts')->where('id', $row->id)->update(['ulid' => strtolower((string) Str::ulid())]);
            }
        });

        Schema::table('payout_accounts', function (Blueprint $table) {
            $table->ulid()->nullable(false)->change();
            $table->unique('ulid');
            $table->unsignedBigInteger('default_key')->nullable()->virtualAs('IF(is_default AND deleted_at IS NULL, user_id, NULL)')->after('is_default');
            $table->unique('default_key');
        });

        Schema::table('cash_ins', function (Blueprint $table) {
            $table->string('request_key', 64)->charset('ascii')->collation('ascii_bin')->nullable()->after('paid_at');
            $table->timestamp('expires_at')->nullable()->after('request_key');
            $table->string('failure_reason', 32)->nullable()->after('expires_at');

            $table->unique(['user_id', 'request_key']);
            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'expires_at']);
            $table->index(['user_id', 'status', 'paid_at']);
            $table->index('paid_at');
        });

        Schema::table('cash_outs', function (Blueprint $table) {
            $table->string('request_key', 64)->charset('ascii')->collation('ascii_bin')->nullable()->after('paid_at');
            $table->unsignedTinyInteger('attempt')->default(0)->after('request_key');
            $table->timestamp('attempted_at')->nullable()->after('attempt');
            $table->boolean('outcome_unknown')->default(false)->after('attempted_at');
            $table->timestamp('failed_at')->nullable()->after('outcome_unknown');
            $table->string('held_reason', 32)->nullable()->after('failed_at');
            $table->timestamp('reversed_at')->nullable()->after('held_reason');

            $table->unique(['user_id', 'request_key']);
            $table->index('paid_at');
            $table->index(['status', 'failed_at']);
        });

        Schema::table('payment_webhooks', function (Blueprint $table) {
            $table->unsignedTinyInteger('attempts')->default(0)->after('error');
            $table->string('event_ref', 100)->nullable()->after('attempts');

            $table->index(['processed_at', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('payment_webhooks', function (Blueprint $table) {
            $table->dropIndex(['processed_at', 'created_at']);
            $table->dropColumn(['attempts', 'event_ref']);
        });

        Schema::table('cash_outs', function (Blueprint $table) {
            $table->dropIndex(['status', 'failed_at']);
            $table->dropIndex(['paid_at']);
            $table->dropUnique(['user_id', 'request_key']);
            $table->dropColumn(['request_key', 'attempt', 'attempted_at', 'outcome_unknown', 'failed_at', 'held_reason', 'reversed_at']);
        });

        // MySQL drops the foreign key's own user_id index once a composite index can serve it, so it is put back before those go.
        if (! Schema::hasIndex('cash_ins', ['user_id'])) {
            Schema::table('cash_ins', function (Blueprint $table) {
                $table->index('user_id', 'cash_ins_user_id_foreign');
            });
        }

        Schema::table('cash_ins', function (Blueprint $table) {
            $table->dropIndex(['paid_at']);
            $table->dropIndex(['user_id', 'status', 'paid_at']);
            $table->dropIndex(['status', 'expires_at']);
            $table->dropIndex(['user_id', 'created_at']);
            $table->dropUnique(['user_id', 'request_key']);
            $table->dropColumn(['request_key', 'expires_at', 'failure_reason']);
        });

        Schema::table('payout_accounts', function (Blueprint $table) {
            $table->dropUnique(['default_key']);
            $table->dropColumn('default_key');
            $table->dropUnique(['ulid']);
            $table->dropColumn('ulid');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('reverify_required_at');
        });
    }
};
