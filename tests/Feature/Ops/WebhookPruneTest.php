<?php

use App\Models\PaymentWebhook;
use App\Services\PaymentWebhookService;
use App\Support\Settings;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Str;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\PaymentFixtures as PF;

/*
| Phase 10 plan task 3 (Q5, D3, D4): `php artisan webhooks:prune`, daily at
| 04:00 Manila on one server, through the maintenance connection
| (config bayanihan.ops.maintenance_connection, `mysql_maintenance`).
|
|   (a) deletes rows with signature_valid = 0, event_id LIKE 'invalid:%',
|       processed_at set and created_at <= now − retention.invalid_webhook_days;
|   (b) replaces the payload with {"pruned": true} on verified, applied rows
|       (processed_at set, error null) with created_at <= now −
|       retention.webhook_payload_days; every other column stays.
| Never touches unprocessed or errored rows, or any other table. Batches of
| 1,000 by id. A missing retention setting fails (non-zero exit) before any
| write. With no maintenance user (DB_MAINT_USERNAME empty) it logs
| webhooks.prune_skipped and exits 0.
|
| The command must take the connection by name (DB::connection(...)) without
| purging it: these tests hand the maintenance connection the test PDO, so it
| sees the rows of the test's open transaction.
*/

beforeEach(function () {
    PF::boot('webhooks.store');
    $this->freezeSecond();
});

function useSharedMaintenanceConnection(): void
{
    expect(config('database.connections.mysql_maintenance'))->toBeArray('The mysql_maintenance connection is not configured');
    config(['database.connections.mysql_maintenance.username' => 'bayanihan_maint_test', 'database.connections.mysql_maintenance.password' => 'unused']);
    $pdo = DB::connection()->getPdo();
    DB::connection('mysql_maintenance')->setPdo($pdo)->setReadPdo($pdo);
}

function pruneWebhooks(): int
{
    return Artisan::call('webhooks:prune');
}

/**
 * @param  array<string, mixed>  $attributes
 */
function storedWebhook(int $daysAgo, array $attributes = []): int
{
    $at = now()->subDays($daysAgo);
    $id = 'evt_fake_'.strtolower((string) Str::ulid());

    return DB::table('payment_webhooks')->insertGetId($attributes + [
        'provider' => 'fake', 'event_id' => $id, 'event_type' => 'checkout.paid', 'signature_valid' => true,
        'payload' => json_encode(['id' => $id, 'type' => 'checkout.paid', 'created' => $at->getTimestamp(), 'data' => ['ref' => 'fake_chk_'.$id, 'amount_centavos' => 51250, 'channel' => 'gcash']]),
        'processed_at' => $at, 'error' => null, 'attempts' => 1, 'event_ref' => 'fake_chk_'.$id, 'created_at' => $at,
    ]);
}

function invalidWebhook(int $daysAgo, array $attributes = []): int
{
    return storedWebhook($daysAgo, $attributes + [
        'event_id' => PaymentWebhookService::INVALID_PREFIX.strtolower((string) Str::ulid()), 'event_type' => 'checkout.paid', 'signature_valid' => false,
        'payload' => json_encode(['claimed_id' => 'evt_fake_forged', 'bytes' => 120, 'truncated_base64' => base64_encode('{"forged":true}')]),
        'error' => 'invalid_signature', 'event_ref' => null,
    ]);
}

function webhookRow(int $id): ?array
{
    $row = DB::table('payment_webhooks')->where('id', $id)->first();

    return $row === null ? null : (array) $row;
}

function webhookPayload(int $id): array
{
    return json_decode((string) DB::table('payment_webhooks')->where('id', $id)->value('payload'), true);
}

/**
 * @return list<string|null> connection names of every DELETE or UPDATE on payment_webhooks
 */
function webhookWritesDuring(Closure $act): array
{
    $names = [];
    DB::listen(function (QueryExecuted $query) use (&$names) {
        if (preg_match('/^\s*(delete|update)\b[^;]*`payment_webhooks`/is', $query->sql) === 1) {
            $names[] = $query->connectionName;
        }
    });

    $act();

    return $names;
}

function otherMoneyTables(): array
{
    return collect(['ledger_entries', 'wallets', 'cash_ins', 'cash_outs', 'admin_logs'])
        ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->get()->map(fn (object $row) => (array) $row)->all()])
        ->all();
}

// --- (a) closed invalid-signature rows -------------------------------------------------

it('deletes closed invalid-signature rows 30 days old and older', function () {
    $exact = invalidWebhook(30);
    $older = invalidWebhook(200);
    useSharedMaintenanceConnection();

    expect(pruneWebhooks())->toBe(0);

    expect(webhookRow($exact))->toBeNull()
        ->and(webhookRow($older))->toBeNull();
});

it('keeps a closed invalid-signature row :dataset old', function (Closure $at) {
    $id = invalidWebhook(0, ['created_at' => $at(), 'processed_at' => $at()]);
    $before = webhookRow($id);
    useSharedMaintenanceConnection();

    pruneWebhooks();

    expect(webhookRow($id))->toBe($before);
})->with([
    '29 days' => [fn () => now()->subDays(29)],
    'one second short of 30 days' => [fn () => now()->subDays(30)->addSecond()],
]);

it('leaves :dataset as it was', function (Closure $make) {
    $id = $make();
    $before = webhookRow($id);
    useSharedMaintenanceConnection();

    pruneWebhooks();

    expect(webhookRow($id))->toBe($before);
})->with([
    'an invalid-signature row not yet closed' => [fn () => invalidWebhook(90, ['processed_at' => null, 'error' => null])],
    'a verified row with an invalid payload (event id invalid:…, error invalid_payload)' => [fn () => storedWebhook(90, [
        'event_id' => PaymentWebhookService::INVALID_PREFIX.strtolower((string) Str::ulid()), 'event_type' => 'invalid', 'error' => 'invalid_payload', 'event_ref' => null,
    ])],
]);

it('never deletes a verified, applied row, however old', function () {
    $id = storedWebhook(1000);
    useSharedMaintenanceConnection();

    pruneWebhooks();

    expect(webhookRow($id))->not->toBeNull();
});

// --- (b) payloads of applied verified events -------------------------------------------

it('replaces the payload of an applied verified event 180 days old with {"pruned": true}, keeping every other column', function () {
    $id = storedWebhook(180);
    $before = webhookRow($id);
    useSharedMaintenanceConnection();

    expect(pruneWebhooks())->toBe(0);

    $after = webhookRow($id);
    expect(webhookPayload($id))->toBe(['pruned' => true])
        ->and(array_diff_key($after, ['payload' => true]))->toBe(array_diff_key($before, ['payload' => true]));
});

it('keeps the payload of an applied verified event :dataset old', function (Closure $at) {
    $id = storedWebhook(0, ['created_at' => $at(), 'processed_at' => $at()]);
    $before = webhookRow($id);
    useSharedMaintenanceConnection();

    pruneWebhooks();

    expect(webhookRow($id))->toBe($before);
})->with([
    '179 days' => [fn () => now()->subDays(179)],
    'one second short of 180 days' => [fn () => now()->subDays(180)->addSecond()],
]);

it('never touches :dataset, however old', function (array $attributes) {
    $id = storedWebhook(400, $attributes);
    $before = webhookRow($id);
    useSharedMaintenanceConnection();

    pruneWebhooks();

    expect(webhookRow($id))->toBe($before);
})->with([
    'an unprocessed event' => [['processed_at' => null, 'attempts' => 3]],
    'an event closed as amount_mismatch' => [['error' => 'amount_mismatch']],
    'an event waiting as unknown_ref' => [['event_type' => 'payout.paid', 'error' => 'unknown_ref', 'processed_at' => null]],
    'a payout event closed as unknown_ref' => [['event_type' => 'payout.paid', 'error' => 'unknown_ref']],
    'an event closed as paid_after_refund' => [['event_type' => 'payout.paid', 'error' => 'paid_after_refund']],
    'an event closed after too many attempts' => [['error' => 'RuntimeException: provider down', 'attempts' => 10]],
]);

it('follows retention.invalid_webhook_days and retention.webhook_payload_days', function () {
    retentionDays(10, 90);
    $deleted = invalidWebhook(10);
    $keptInvalid = invalidWebhook(9);
    $stubbed = storedWebhook(90);
    $keptPayload = storedWebhook(89);
    useSharedMaintenanceConnection();

    pruneWebhooks();

    expect(webhookRow($deleted))->toBeNull()
        ->and(webhookRow($keptInvalid))->not->toBeNull()
        ->and(webhookPayload($stubbed))->toBe(['pruned' => true])
        ->and(webhookPayload($keptPayload))->not->toBe(['pruned' => true]);
});

function retentionDays(int $invalidDays, int $payloadDays): void
{
    DB::table('settings')->updateOrInsert(['key' => 'retention'], ['value' => json_encode(['invalid_webhook_days' => $invalidDays, 'webhook_payload_days' => $payloadDays])]);
    Settings::flush();
}

it('refuses to run when :dataset, changing nothing', function (Closure $break) {
    $invalid = invalidWebhook(400);
    $applied = storedWebhook(400);
    $break();
    Settings::flush();
    $before = [webhookRow($invalid), webhookRow($applied)];
    useSharedMaintenanceConnection();

    expect(pruneWebhooks())->not->toBe(0)
        ->and([webhookRow($invalid), webhookRow($applied)])->toBe($before);
})->with([
    'the retention row is missing' => [fn () => DB::table('settings')->where('key', 'retention')->delete()],
    'retention.invalid_webhook_days is missing' => [fn () => DB::table('settings')->where('key', 'retention')->update(['value' => json_encode(['webhook_payload_days' => 180])])],
    'retention.webhook_payload_days is missing' => [fn () => DB::table('settings')->where('key', 'retention')->update(['value' => json_encode(['invalid_webhook_days' => 30])])],
    'retention.invalid_webhook_days is 0' => [fn () => DB::table('settings')->where('key', 'retention')->update(['value' => json_encode(['invalid_webhook_days' => 0, 'webhook_payload_days' => 180])])],
]);

it('prunes more than one batch of 1,000', function () {
    $rows = [];
    $at = now()->subDays(400);

    foreach (range(1, 2100) as $i) {
        $rows[] = [
            'provider' => 'fake', 'event_id' => "invalid:batch{$i}", 'event_type' => 'checkout.paid', 'signature_valid' => false,
            'payload' => json_encode(['claimed_id' => "evt_{$i}", 'bytes' => 10, 'truncated_base64' => 'e30=']), 'processed_at' => $at,
            'error' => 'invalid_signature', 'attempts' => 0, 'event_ref' => null, 'created_at' => $at,
        ];
        $rows[] = [
            'provider' => 'fake', 'event_id' => "evt_fake_batch{$i}", 'event_type' => 'checkout.paid', 'signature_valid' => true,
            'payload' => json_encode(['id' => "evt_fake_batch{$i}", 'data' => ['ref' => "fake_chk_batch{$i}"]]), 'processed_at' => $at,
            'error' => null, 'attempts' => 1, 'event_ref' => "fake_chk_batch{$i}", 'created_at' => $at,
        ];
    }

    foreach (array_chunk($rows, 700) as $chunk) {
        DB::table('payment_webhooks')->insert($chunk);
    }

    useSharedMaintenanceConnection();

    pruneWebhooks();

    expect(DB::table('payment_webhooks')->where('signature_valid', false)->count())->toBe(0)
        ->and(DB::table('payment_webhooks')->where('signature_valid', true)->count())->toBe(2100)
        ->and(DB::table('payment_webhooks')->where('payload', '!=', DB::raw("CAST('{\"pruned\": true}' AS JSON)"))->count())->toBe(0);
});

it('changes nothing when it runs a second time', function () {
    invalidWebhook(100);
    invalidWebhook(5);
    storedWebhook(300);
    storedWebhook(20);
    storedWebhook(300, ['error' => 'amount_mismatch']);
    useSharedMaintenanceConnection();
    pruneWebhooks();
    $first = DB::table('payment_webhooks')->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all();

    expect(pruneWebhooks())->toBe(0)
        ->and(DB::table('payment_webhooks')->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all())->toBe($first)
        ->and($first)->toHaveCount(4);
});

it('writes only through the maintenance connection', function () {
    invalidWebhook(100);
    storedWebhook(300);
    useSharedMaintenanceConnection();

    $connections = webhookWritesDuring(fn () => pruneWebhooks());

    expect($connections)->not->toBeEmpty()
        ->and(array_unique($connections))->toBe(['mysql_maintenance']);
});

it('never touches the ledger, wallets, cash-ins, cash-outs or admin logs', function () {
    $cashIn = PF::pendingCashIn(PF::tierOne(), 500);
    PF::checkoutEvent($cashIn)[0]->assertOk();
    DB::table('payment_webhooks')->update(['created_at' => now()->subDays(400), 'processed_at' => now()->subDays(400)]);
    $before = otherMoneyTables();
    useSharedMaintenanceConnection();

    pruneWebhooks();

    expect(otherMoneyTables())->toBe($before)
        ->and(PaymentWebhook::query()->sole()->payload)->toBe(['pruned' => true]);
});

it('skips cleanly, logging webhooks.prune_skipped, when no maintenance user is configured', function () {
    config(['database.connections.mysql_maintenance.username' => '', 'database.connections.mysql_maintenance.password' => '']);
    $invalid = invalidWebhook(400);
    $applied = storedWebhook(400);
    $before = [webhookRow($invalid), webhookRow($applied)];
    $messages = [];
    Events::listen(MessageLogged::class, function (MessageLogged $logged) use (&$messages) {
        $messages[] = $logged->message;
    });

    $writes = webhookWritesDuring(function () {
        expect(pruneWebhooks())->toBe(0);
    });

    expect($messages)->toContain('webhooks.prune_skipped')
        ->and($writes)->toBe([])
        ->and([webhookRow($invalid), webhookRow($applied)])->toBe($before);
});

// --- a stubbed row afterwards ----------------------------------------------------------

it('never processes a stubbed row again', function () {
    $cashIn = PF::pendingCashIn(PF::tierOne(), 500);
    PF::checkoutEvent($cashIn)[0]->assertOk();
    DB::table('payment_webhooks')->update(['created_at' => now()->subDays(200), 'processed_at' => now()->subDays(200)]);
    useSharedMaintenanceConnection();
    pruneWebhooks();
    $webhook = PaymentWebhook::query()->sole();
    $before = PF::state();

    app(PaymentWebhookService::class)->process($webhook);

    expect(PF::state())->toBe($before)
        ->and($webhook->fresh()->payload)->toBe(['pruned' => true]);
});

it('still renders the settlements page and the cash-ins page for a day whose events were stubbed', function () {
    $at = now()->subDays(200)->startOfDay()->addHours(2);
    $this->travelTo($at);
    $cashIn = PF::pendingCashIn(PF::tierOne(), 500);
    PF::checkoutEvent($cashIn)[0]->assertOk();
    $this->travelBack();
    $this->freezeSecond();
    useSharedMaintenanceConnection();
    pruneWebhooks();
    expect(PaymentWebhook::query()->sole()->payload)->toBe(['pruned' => true]);
    $admin = AF::staff('admin');
    $day = $at->copy()->setTimezone('Asia/Manila')->format('Y-m-d');

    AF::assertPage(AF::get($admin, "/admin/settlements?day={$day}"), 'Admin/Settlements/Index');
    AF::get($admin, '/admin/cash-ins')->assertOk();
});

// --- schedule ---------------------------------------------------------------------------

it('schedules webhooks:prune daily at 04:00 Manila time on one server', function () {
    $event = collect(app(Schedule::class)->events())->first(fn (Event $event) => str_contains((string) $event->command, 'webhooks:prune'));

    expect($event)->not->toBeNull('webhooks:prune is not scheduled');
    expect($event->nextRunDate()->setTimezone('Asia/Manila')->format('H:i'))->toBe('04:00')
        ->and($event->nextRunDate(now()->addDay())->diffInHours($event->nextRunDate(now()->addDays(2))))->toEqual(24.0)
        ->and($event->onOneServer)->toBeTrue();
});
