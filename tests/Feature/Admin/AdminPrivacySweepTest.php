<?php

use App\Enums\CashOutStatus;
use App\Enums\TaskStatus;
use App\Models\Verification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 10: every 8a console page, as every role. No page carries a
| password, a 2FA secret, a remember token or an address. A moderator's
| pages carry no money keys. The legal name and birth date appear only on
| the user page (the ID review is checked in VerificationQueueTest); the
| phone only there, on the users list and on the ID review; the exact pin
| only on the task page; report details only on the report page.
|
| Plan task 18: the 8b pages (money, adjustments, fraud flags, settings,
| reference data, staff) as every role that may open them carry no secret,
| no address, no phone, legal name or birth date, no exact pin and no
| report details; the only 8b page a moderator opens carries no money keys.
*/

const SWEEP_DETAILS = 'Nagbebenta siya ng pekeng gamot sa grupo.';

const SWEEP_PHONE = '+639175550101';

const SWEEP_LEGAL = 'Ana Lourdes Villanueva';

const SWEEP_BIRTH = '1990-07-21';

beforeEach(function () {
    R::boot();
    Storage::fake('private');
    [$this->poster, $this->worker] = R::pair();
    $this->poster->forceFill(['phone' => SWEEP_PHONE, 'legal_name' => SWEEP_LEGAL, 'birth_date' => SWEEP_BIRTH, 'tier' => 2])->save();
    Verification::factory()->for($this->poster)->create(['status' => 'approved', 'reviewed_at' => now()]);

    $this->task = A::lockedTask($this->poster, 300, ['status' => TaskStatus::ProofSubmitted, 'worker_id' => $this->worker->id, 'applications_open' => false, 'standing_band' => 2]);
    W::chat($this->task, $this->worker, 'Andito na po ako.');
    $this->dispute = R::disputeRow($this->task, ['status' => 'open', 'statement_worker' => 'Tapos na po.']);
    $report = R::reportRow(T::poster(0, 2), 'user', $this->poster->id, $this->poster->id);
    DB::table('reports')->where('id', $report)->update(['details' => SWEEP_DETAILS]);

    $other = AF::staff('admin');
    DB::table('admin_logs')->insert([
        'admin_user_id' => $other->id, 'role' => 'admin', 'action' => 'user_note', 'subject_type' => 'user', 'subject_id' => $this->worker->id,
        'before' => null, 'after' => null, 'amount' => null, 'reason' => 'Old note', 'approved_by' => null, 'ip' => '198.51.100.77', 'created_at' => now(),
    ]);
});

/**
 * @return array<string, Closure(object): string>
 */
function sweepPages(): array
{
    return [
        'dashboard' => fn () => '/admin',
        'ID queue' => fn () => '/admin/verifications',
        'ID review' => fn ($t) => "/admin/verifications/{$t->poster->ulid}",
        'dispute queue' => fn () => '/admin/disputes',
        'dispute page' => fn ($t) => "/admin/disputes/{$t->dispute->ulid}",
        'report queue' => fn () => '/admin/reports?tab=user',
        'report page' => fn ($t) => "/admin/reports/user/{$t->poster->ulid}",
        'users list' => fn () => '/admin/users',
        'user page' => fn ($t) => "/admin/users/{$t->poster->ulid}",
        'task page' => fn ($t) => "/admin/tasks/{$t->task->ulid}",
        'task chat' => fn ($t) => "/admin/tasks/{$t->task->ulid}/chat",
        'audit log' => fn () => '/admin/logs',
    ];
}

dataset('page × role', function () {
    foreach (array_keys(sweepPages()) as $page) {
        foreach (AF::ROLES as $role) {
            yield "{$role}: {$page}" => [$page, $role];
        }
    }
});

it('keeps secrets, addresses and other staff emails off every page (:dataset)', function (string $page, string $role) {
    $staff = AF::staff($role);

    $response = AF::get($staff, sweepPages()[$page]($this));

    $response->assertOk();
    AF::assertNoKeys($response, AF::SECRET_KEYS);
    expect(AF::propsJson($response))->not->toContain('198.51.100.77')
        ->not->toContain(AF::secret($staff));
})->with('page × role');

it('sends a moderator no money on any page (:dataset)', function (string $page) {
    AF::assertNoKeys(AF::get(AF::staff('moderator'), sweepPages()[$page]($this)), AF::MONEY_KEYS);
})->with(array_keys(sweepPages()));

it('shows the legal name and birth date on the user page only (:dataset)', function (string $page) {
    $json = AF::propsJson(AF::get(AF::staff('admin'), sweepPages()[$page]($this)));

    foreach ([SWEEP_LEGAL, SWEEP_BIRTH] as $private) {
        $page === 'user page'
            ? expect($json)->toContain($private)
            : expect($json)->not->toContain($private);
    }
})->with(array_values(array_diff(array_keys(sweepPages()), ['ID review'])));

it('shows the phone only on the users list, the user page and the ID review (:dataset)', function (string $page) {
    expect(AF::propsJson(AF::get(AF::staff('admin'), sweepPages()[$page]($this))))->not->toContain(SWEEP_PHONE);
})->with(array_values(array_diff(array_keys(sweepPages()), ['users list', 'user page', 'ID review'])));

it('shows the exact pin and landmark on the task page and nowhere else (:dataset)', function (string $page) {
    $json = AF::propsJson(AF::get(AF::staff('owner'), sweepPages()[$page]($this)));

    foreach (['9.30712', '123.30891', T::LANDMARK] as $pin) {
        $page === 'task page'
            ? expect($json)->toContain($pin)
            : expect($json)->not->toContain($pin);
    }
})->with(array_keys(sweepPages()));

it('never shows a moderator the exact pin or landmark (:dataset)', function (string $page) {
    $json = AF::propsJson(AF::get(AF::staff('moderator'), sweepPages()[$page]($this)));

    foreach (['9.30712', '123.30891', T::LANDMARK] as $pin) {
        expect($json)->not->toContain($pin);
    }
})->with(array_keys(sweepPages()));

it('shows report details only on the report page (:dataset)', function (string $page) {
    $json = AF::propsJson(AF::get(AF::staff('admin'), sweepPages()[$page]($this)));

    expect(str_contains($json, SWEEP_DETAILS))->toBe($page === 'report page');
})->with(array_keys(sweepPages()));

/**
 * 8b rows naming the poster, built only by the 8b sweeps.
 */
function sweep8bWorld(object $t): void
{
    WF::fund($t->poster, 500);
    DB::table('adjustment_requests')->insert([
        'ulid' => strtolower((string) Str::ulid()), 'user_id' => $t->poster->id, 'amount' => -1500, 'reason' => 'Duplicate cash-in',
        'requested_by' => AF::staff('admin')->id, 'status' => 'pending', 'idempotency_key' => 'sweep-request-1',
        'expires_at' => now()->addHours(72), 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('fraud_flags')->insert([
        'ulid' => strtolower((string) Str::ulid()), 'kind' => 'pair_trading', 'user_id' => $t->poster->id, 'other_user_id' => $t->worker->id,
        'details' => json_encode(['task_ulids' => [$t->task->ulid]]), 'status' => 'open', 'dedupe_key' => 'sweep-flag-1', 'created_at' => now(), 'updated_at' => now(),
    ]);
    AF::staff('moderator', linked: $t->worker);
}

/**
 * [uri builder, roles that may open it]
 *
 * @return array<string, array{0: Closure(object): string, 1: list<string>}>
 */
function sweepPages8b(): array
{
    $money = ['owner', 'admin'];

    return [
        'ledger by user' => [fn ($t) => "/admin/ledger?user={$t->poster->ulid}", $money],
        'ledger by task' => [fn ($t) => "/admin/ledger?task={$t->task->ulid}", $money],
        'cash-ins' => [fn () => '/admin/cash-ins', $money],
        'cash-outs' => [fn () => '/admin/cash-outs', $money],
        'adjustments' => [fn () => '/admin/adjustments', $money],
        'adjustment form' => [fn ($t) => "/admin/adjustments/create?user={$t->poster->ulid}", $money],
        'fraud flags' => [fn () => '/admin/fraud-flags', $money],
        'settings' => [fn () => '/admin/settings', $money],
        'moderation words' => [fn () => '/admin/moderation-words', AF::ROLES],
        'categories' => [fn () => '/admin/categories', $money],
        'barangays' => [fn () => '/admin/barangays', $money],
        'staff list' => [fn () => '/admin/staff', ['owner']],
    ];
}

dataset('8b page × allowed role', function () {
    foreach (sweepPages8b() as $page => [, $roles]) {
        foreach ($roles as $role) {
            yield "{$role}: {$page}" => [$page, $role];
        }
    }
});

it('keeps secrets, addresses, private identity, the pin and report details off every 8b page (:dataset)', function (string $page, string $role) {
    sweep8bWorld($this);
    $staff = AF::staff($role);

    $response = AF::get($staff, sweepPages8b()[$page][0]($this));

    $response->assertOk();
    AF::assertNoKeys($response, AF::SECRET_KEYS);
    $json = AF::propsJson($response);

    foreach (['198.51.100.77', AF::secret($staff), SWEEP_PHONE, SWEEP_LEGAL, SWEEP_BIRTH, SWEEP_DETAILS, '9.30712', '123.30891', T::LANDMARK] as $private) {
        expect($json)->not->toContain($private);
    }
})->with('8b page × allowed role');

it('sends a moderator no money on the 8b pages, whether shown or refused (:dataset)', function (string $page) {
    sweep8bWorld($this);

    AF::assertNoKeys(AF::get(AF::staff('moderator'), sweepPages8b()[$page][0]($this)), AF::MONEY_KEYS);
})->with(array_keys(sweepPages8b()));

/*
| Plan task 16 (9b): the payout queue with held, failed and stuck rows, the
| settlement page with a webhook problem, the cash-ins page with its events and
| a fast cash-out flag on the fraud page. As every role that may open them they
| carry no secret, no account number, account or legal name, phone, birth date,
| pin, report detail or webhook payload; a moderator's refusal carries no money.
*/

const SWEEP_ACCOUNT = '09175550166';

/**
 * 9b rows naming the poster, with payments live on the fake driver.
 */
function sweep9bWorld(object $t): void
{
    config([
        'bayanihan.payments_live' => true,
        'bayanihan.payments.driver' => 'fake',
        'bayanihan.payments.fake.webhook_secret' => PF::SECRET,
        'bayanihan.payments.fake.fee_percent_tenths' => PF::FEE_TENTHS,
    ]);
    RecordingGateway::install();
    WF::fund($t->poster, 5000);
    $account = PF::account($t->poster, SWEEP_ACCOUNT, name: SWEEP_LEGAL);
    PF::cashOutIn(CashOutStatus::Held, $t->poster, $account, 1000, ['held_reason' => 'fraud_review', 'account_name' => SWEEP_LEGAL]);
    PF::cashOutIn(CashOutStatus::Failed, $t->poster, $account, 1000, ['failed_at' => now(), 'failure_reason' => 'account_invalid', 'attempt' => 1, 'account_name' => SWEEP_LEGAL]);
    $stuck = PF::cashOutIn(CashOutStatus::Processing, $t->poster, $account, 1000, ['outcome_unknown' => false, 'provider_ref' => 'rec_po_sweep_stuck', 'attempted_at' => now()->subHours(4), 'account_name' => SWEEP_LEGAL]);
    $cashIn = PF::pendingCashIn($t->poster, 500);
    PF::checkoutEvent($cashIn, amount: 100)[0]->assertOk();
    DB::table('fraud_flags')->insert([
        'ulid' => strtolower((string) Str::ulid()), 'kind' => 'fast_cash_out', 'user_id' => $t->poster->id, 'other_user_id' => null,
        'details' => json_encode(['cash_out_ulid' => $stuck->ulid, 'cash_in_ulids' => [$cashIn->ulid], 'hours' => 24, 'points' => 1000]),
        'status' => 'open', 'dedupe_key' => "fast_cash_out:{$stuck->id}", 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/**
 * @return array<string, array{0: Closure(object): string, 1: list<string>}>
 */
function sweepPages9b(): array
{
    $money = ['owner', 'admin'];

    return [
        'cash-outs' => [fn () => '/admin/cash-outs', $money],
        'failed payouts' => [fn () => '/admin/cash-outs?status=failed', $money],
        'cash-ins' => [fn () => '/admin/cash-ins', $money],
        // The page compares only finished Manila days, so the clock moves to the day after the rows.
        'settlements' => [function () {
            test()->travel(1)->days();

            return '/admin/settlements?day='.now('Asia/Manila')->subDay()->format('Y-m-d');
        }, $money],
        'fraud flags' => [fn () => '/admin/fraud-flags', $money],
        'dashboard' => [fn () => '/admin', AF::ROLES],
    ];
}

dataset('9b page × allowed role', function () {
    foreach (sweepPages9b() as $page => [, $roles]) {
        foreach ($roles as $role) {
            yield "{$role}: {$page}" => [$page, $role];
        }
    }
});

it('keeps secrets, account numbers, private identity and payloads off every 9b page (:dataset)', function (string $page, string $role) {
    sweep9bWorld($this);
    $staff = AF::staff($role);

    $response = AF::get($staff, sweepPages9b()[$page][0]($this));

    $response->assertOk();
    AF::assertNoKeys($response, [...AF::SECRET_KEYS, 'account_number', 'account_name', 'legal_name', 'payload', 'request_key']);
    $json = AF::propsJson($response);

    foreach (['198.51.100.77', AF::secret($staff), SWEEP_PHONE, SWEEP_LEGAL, SWEEP_BIRTH, SWEEP_DETAILS, SWEEP_ACCOUNT, substr(SWEEP_ACCOUNT, 1), PF::SECRET, '9.30712', '123.30891', T::LANDMARK] as $private) {
        expect($json)->not->toContain($private);
    }
})->with('9b page × allowed role');

it('sends a moderator no money on the 9b pages, whether shown or refused (:dataset)', function (string $page) {
    sweep9bWorld($this);

    AF::assertNoKeys(AF::get(AF::staff('moderator'), sweepPages9b()[$page][0]($this)), AF::MONEY_KEYS);
})->with(array_keys(sweepPages9b()));
