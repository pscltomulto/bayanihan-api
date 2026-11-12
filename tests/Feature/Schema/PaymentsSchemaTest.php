<?php

use App\Enums\PayoutChannel;
use App\Models\CashIn;
use App\Models\CashOut;
use App\Models\PaymentWebhook;
use App\Models\PayoutAccount;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PaymentFixtures as PF;

/*
| Plan task 3 (D3, D4, D5): the Phase 9 schema rules that SchemaTest's column
| and index lists cannot show: one default payout account per user held by the
| generated unique default_key, the ulid route key of payout accounts, request
| keys compared byte for byte, defaults of the new counters, and the model
| casts and hidden attributes. The migration's up/down on existing rows is in
| tests/Concurrency/PaymentsMigrationTest.php (DDL commits, so it cannot run
| inside a RefreshDatabase transaction).
*/

beforeEach(fn () => PF::boot());

/**
 * @return object{type: string, nullable: string, default: string|null, extra: string, generation: string|null}
 */
function paymentsColumn(string $table, string $column): object
{
    return DB::selectOne(
        'SELECT COLUMN_TYPE AS type, IS_NULLABLE AS nullable, COLUMN_DEFAULT AS `default`, EXTRA AS extra, GENERATION_EXPRESSION AS generation FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$table, $column],
    ) ?? throw new RuntimeException("{$table}.{$column} is missing");
}

function rawPayoutAccount(User $user, bool $default, ?string $deletedAt = null, string $number = PF::NUMBER): int
{
    return DB::table('payout_accounts')->insertGetId([
        'ulid' => strtolower((string) Str::ulid()), 'user_id' => $user->id, 'channel' => 'gcash', 'account_number' => $number,
        'account_name' => (string) $user->legal_name, 'is_default' => $default, 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => $deletedAt,
    ]);
}

it('makes payout_accounts.default_key a generated column of user_id for a live default only', function () {
    $column = paymentsColumn('payout_accounts', 'default_key');

    expect($column->extra)->toContain('GENERATED')
        ->and((string) $column->generation)->toContain('user_id')
        ->and((string) $column->generation)->toContain('is_default')
        ->and((string) $column->generation)->toContain('deleted_at');
});

it('fills default_key with the user id for a live default and leaves it null otherwise', function () {
    $user = PF::tierTwo();
    $default = rawPayoutAccount($user, true);
    $other = rawPayoutAccount($user, false, number: '09181234567');
    $deleted = rawPayoutAccount($user, true, now()->toDateTimeString(), '09191234567');

    $keys = DB::table('payout_accounts')->pluck('default_key', 'id');

    expect((int) $keys[$default])->toBe($user->id)
        ->and($keys[$other])->toBeNull()
        ->and($keys[$deleted])->toBeNull();
});

it('refuses a second live default payout account for one user', function () {
    $user = PF::tierTwo();
    rawPayoutAccount($user, true);

    expect(fn () => rawPayoutAccount($user, true, number: '09181234567'))->toThrow(QueryException::class);
});

it('lets a new default in once the old default is soft-deleted', function () {
    $user = PF::tierTwo();
    rawPayoutAccount($user, true, now()->toDateTimeString());

    rawPayoutAccount($user, true, number: '09181234567');

    expect(DB::table('payout_accounts')->where('user_id', $user->id)->whereNull('deleted_at')->where('is_default', true)->count())->toBe(1);
});

it('lets two users each have their own default', function () {
    rawPayoutAccount(PF::tierTwo(), true);
    rawPayoutAccount(PF::tierTwo(), true);

    expect(DB::table('payout_accounts')->where('is_default', true)->count())->toBe(2);
});

it('gives each payout account a ulid route key', function () {
    $user = PF::tierTwo();
    $account = PF::account($user);

    expect($account->ulid)->toBeString()->toHaveLength(26)
        ->and($account->getRouteKeyName())->toBe('ulid')
        ->and(PayoutAccount::query()->where('ulid', $account->ulid)->sole()->id)->toBe($account->id);
});

it('keeps the payout account number hidden on the model', function () {
    $account = PF::account(PF::tierTwo());

    expect($account->toArray())->not->toHaveKey('account_number');
});

it('compares cash-in request keys byte for byte: the same key twice for one user is refused', function () {
    $user = PF::tierOne();
    PF::pendingCashIn($user, 100, ['request_key' => 'Buy-500-Key']);

    expect(fn () => PF::pendingCashIn($user, 100, ['request_key' => 'Buy-500-Key']))->toThrow(QueryException::class);
});

it('compares cash-in request keys byte for byte: keys differing only in case are two keys', function () {
    $user = PF::tierOne();
    PF::pendingCashIn($user, 100, ['request_key' => 'Buy-500-Key']);
    PF::pendingCashIn($user, 100, ['request_key' => 'buy-500-key']);

    expect(CashIn::query()->where('user_id', $user->id)->count())->toBe(2);
});

it('lets two users use the same cash-in request key', function () {
    PF::pendingCashIn(PF::tierOne(), 100, ['request_key' => 'same-key-0001']);
    PF::pendingCashIn(PF::tierOne(), 100, ['request_key' => 'same-key-0001']);

    expect(CashIn::query()->where('request_key', 'same-key-0001')->count())->toBe(2);
});

it('compares cash-out request keys byte for byte (:dataset)', function (string $second, bool $refused) {
    [$user, $account] = PF::tierTwoWithAccount(5000);
    PF::requestedCashOut($user, $account, 100, attributes: ['request_key' => 'CashOut-Key-1']);

    $make = fn () => PF::requestedCashOut($user, $account, 100, attributes: ['request_key' => $second]);

    if ($refused) {
        expect($make)->toThrow(QueryException::class);
    } else {
        $make();
        expect(CashOut::query()->where('user_id', $user->id)->count())->toBe(2);
    }
})->with([
    'the same key' => ['CashOut-Key-1', true],
    'another case' => ['cashout-key-1', false],
]);

it('stores request keys as ascii_bin VARCHAR(64)', function () {
    foreach (['cash_ins', 'cash_outs'] as $table) {
        $column = DB::selectOne('SELECT COLUMN_TYPE AS type, COLLATION_NAME AS collation FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, 'request_key']);
        expect($column->type)->toBe('varchar(64)', $table)
            ->and($column->collation)->toBe('ascii_bin', $table);
    }
});

it('defaults the new cash-out and webhook counters (:dataset)', function (string $table, string $column, string $default) {
    $info = paymentsColumn($table, $column);

    expect((string) $info->default)->toBe($default)
        ->and($info->nullable)->toBe('NO');
})->with([
    ['cash_outs', 'attempt', '0'],
    ['cash_outs', 'outcome_unknown', '0'],
    ['payment_webhooks', 'attempts', '0'],
]);

it('casts the new cash-in and cash-out columns', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashIn = PF::pendingCashIn($user, 100);
    $cashOut = PF::requestedCashOut($user, $account, 500);
    $cashOut->forceFill(['failed_at' => now(), 'reversed_at' => now(), 'attempted_at' => now()])->save();
    $cashOut = $cashOut->fresh();

    expect($cashIn->expires_at)->toBeInstanceOf(DateTimeInterface::class)
        ->and($cashOut->attempt)->toBe(0)
        ->and($cashOut->outcome_unknown)->toBeFalse()
        ->and($cashOut->failed_at)->toBeInstanceOf(DateTimeInterface::class)
        ->and($cashOut->reversed_at)->toBeInstanceOf(DateTimeInterface::class)
        ->and($cashOut->attempted_at)->toBeInstanceOf(DateTimeInterface::class);
});

it('keeps the cash-out snapshot and the webhook payload hidden on the models', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::requestedCashOut($user, $account, 500);
    $webhook = PaymentWebhook::factory()->create();

    expect($cashOut->toArray())->not->toHaveKeys(['account_number', 'account_name'])
        ->and($webhook->toArray())->not->toHaveKey('payload');
});

it('accepts each payout channel on a payout account', function () {
    $user = PF::tierTwo();
    PF::account($user, '09171234567', PayoutChannel::Gcash);
    PF::account($user, '09181234567', PayoutChannel::Maya);

    expect(PayoutAccount::query()->where('user_id', $user->id)->pluck('channel')->map->value->sort()->values()->all())->toBe(['gcash', 'maya']);
});
