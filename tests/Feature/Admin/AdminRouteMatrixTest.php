<?php

use App\Enums\CashOutStatus;
use App\Enums\TaskModeration;
use App\Enums\TaskPhotoKind;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\AdminUser;
use App\Models\ModerationWord;
use App\Models\User;
use App\Models\Verification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan tasks 10 and 18: every 8a and 8b console route against the hand-written
| AdminFixtures::ROLE_MATRIX, for each role, and for the four ways in
| without a usable console session: no confirmed 2FA (→ setup), inactive
| (→ login), guest (→ login), app user (→ login). An allowed GET answers
| 200; an allowed POST redirects and writes its one log; a denied request
| answers the 403 Admin/Error page and writes nothing.
|
| 8b routes (marked '8b') get their own world on top of the 8a one, so the 8a
| rows never depend on 8b tables; their "nothing written" checks also cover
| the 8b tables. Their contracts are stated in the 8b test files
| (Money/, Fraud/, Settings/, ReferenceData/, Staff/).
|
| Plan task 16: the 9b routes (marked '9b') — the settlement page (money.view)
| and the payout actions (payouts.manage) — in their own world with payments
| live and the RecordingGateway; contracts in Money/PayoutAdminTest.php and
| Money/SettlementTest.php.
*/

/**
 * A world in which every 8a action is valid once.
 *
 * @return array<string, mixed>
 */
function matrixWorld(): array
{
    R::boot();
    AF::confirmPassword();
    Storage::fake('private');
    [$poster, $worker] = R::pair();

    $applicantUser = User::factory()->tier1()->create();
    $verification = Verification::factory()->for($applicantUser)->create();
    Storage::disk('private')->put($verification->id_image_path, 'id-bytes');

    $disputed = A::lockedTask($poster, 300, [
        'status' => TaskStatus::ProofSubmitted, 'worker_id' => $worker->id, 'applications_open' => false, 'standing_band' => 2,
    ]);
    $dispute = R::disputeRow($disputed, ['status' => 'open', 'statement_worker' => 'Tapos na po.']);
    [$evidence] = R::evidenceRows($dispute, $poster, 1);
    W::workPhotos($disputed, TaskPhotoKind::Proof, 1);

    $reported = T::poster(0);
    R::reportRow(T::poster(0, 2), 'user', $reported->id, $reported->id);

    $clean = A::lockedTask(T::poster(1000), 200);
    $hidden = T::task(T::poster(0), ['moderation' => TaskModeration::Hidden]);
    $held = T::task(T::poster(0), ['moderation' => TaskModeration::Held]);

    $suspended = T::poster(0);
    $suspended->forceFill(['status' => UserStatus::Suspended, 'suspended_reason' => 'Scam'])->save();
    $tier2 = T::poster(0, 2);
    $plain = T::poster(0);

    return compact('applicantUser', 'verification', 'disputed', 'dispute', 'evidence', 'reported', 'clean', 'hidden', 'held', 'suspended', 'tier2', 'plain');
}

/**
 * [method, uri builder, body (or a builder taking the world), ability]
 *
 * @return array<string, array{0: string, 1: Closure(array): string, 2: array<string, mixed>|Closure(array): array<string, mixed>, 3: string}>
 */
function consoleRoutes(): array
{
    return [
        'dashboard' => ['GET', fn () => '/admin', [], 'dashboard'],
        'ID queue' => ['GET', fn () => '/admin/verifications', [], 'verifications.review'],
        'ID review' => ['GET', fn ($w) => "/admin/verifications/{$w['applicantUser']->ulid}", [], 'verifications.review'],
        'ID image' => ['GET', fn ($w) => "/admin/verifications/{$w['applicantUser']->ulid}/images/id", [], 'verifications.review'],
        'ID approve' => ['POST', fn ($w) => "/admin/verifications/{$w['applicantUser']->ulid}/approve", fn ($w) => ['verification_id' => $w['verification']->id, 'legal_name' => 'Rosa Maria Dumaguete', 'birth_date' => '1994-03-15'], 'verifications.review'],
        'ID reject' => ['POST', fn ($w) => "/admin/verifications/{$w['applicantUser']->ulid}/reject", fn ($w) => ['verification_id' => $w['verification']->id, 'reason' => 'blurry'], 'verifications.review'],
        'dispute queue' => ['GET', fn () => '/admin/disputes', [], 'disputes.view'],
        'dispute page' => ['GET', fn ($w) => "/admin/disputes/{$w['dispute']->ulid}", [], 'disputes.view'],
        'dispute photo' => ['GET', fn ($w) => "/admin/disputes/{$w['dispute']->ulid}/photos/{$w['evidence']->ulid}", [], 'disputes.view'],
        'dispute resolve' => ['POST', fn ($w) => "/admin/disputes/{$w['dispute']->ulid}/resolve", ['outcome' => 'refund_poster', 'note' => 'Walang patunay na natapos ang trabaho.'], 'disputes.resolve'],
        'report queue' => ['GET', fn () => '/admin/reports', [], 'reports.moderate'],
        'report page' => ['GET', fn ($w) => "/admin/reports/user/{$w['reported']->ulid}", [], 'reports.moderate'],
        'report dismiss' => ['POST', fn ($w) => "/admin/reports/user/{$w['reported']->ulid}/dismiss", ['reason' => 'Not a violation'], 'reports.moderate'],
        'task hide' => ['POST', fn ($w) => "/admin/tasks/{$w['clean']->ulid}/hide", ['reason' => 'Prohibited item'], 'reports.moderate'],
        'task restore' => ['POST', fn ($w) => "/admin/tasks/{$w['hidden']->ulid}/restore", ['reason' => 'Reports were wrong'], 'reports.moderate'],
        'task approve' => ['POST', fn ($w) => "/admin/tasks/{$w['held']->ulid}/approve", ['reason' => 'Word used innocently'], 'reports.moderate'],
        'task remove' => ['POST', fn ($w) => "/admin/tasks/{$w['clean']->ulid}/remove", ['reason' => 'Prohibited item'], 'tasks.remove'],
        'task page' => ['GET', fn ($w) => "/admin/tasks/{$w['disputed']->ulid}", [], 'users.view'],
        'task chat' => ['GET', fn ($w) => "/admin/tasks/{$w['disputed']->ulid}/chat", [], 'users.view'],
        'task photo' => ['GET', fn ($w) => "/admin/tasks/{$w['disputed']->ulid}/photos/proof-0", [], 'users.view'],
        'users list' => ['GET', fn () => '/admin/users', [], 'users.view'],
        'user page' => ['GET', fn ($w) => "/admin/users/{$w['plain']->ulid}", [], 'users.view'],
        'user warn' => ['POST', fn ($w) => "/admin/users/{$w['plain']->ulid}/warn", ['message' => 'Please keep it polite.'], 'users.warn'],
        'user suspend' => ['POST', fn ($w) => "/admin/users/{$w['plain']->ulid}/suspend", ['reason' => 'Scam'], 'users.suspend'],
        'user reinstate' => ['POST', fn ($w) => "/admin/users/{$w['suspended']->ulid}/reinstate", ['reason' => 'Appeal accepted'], 'users.suspend'],
        'user reset tier' => ['POST', fn ($w) => "/admin/users/{$w['tier2']->ulid}/reset-tier", ['reason' => 'Fake ID'], 'users.reset_tier'],
        'user note' => ['POST', fn ($w) => "/admin/users/{$w['plain']->ulid}/notes", ['note' => 'Called about the delay.'], 'users.note'],
        'audit log' => ['GET', fn () => '/admin/logs', [], 'logs.view'],
    ];
}

/**
 * The 8a world plus one valid target for every 8b action.
 *
 * @return array<string, mixed>
 */
function matrixWorld8b(): array
{
    $world = matrixWorld();

    $funded = T::poster(3000);
    $requester = AF::staff('admin');
    $request = DB::table('adjustment_requests')->insertGetId([
        'ulid' => strtolower((string) Str::ulid()), 'user_id' => $funded->id, 'amount' => -1500, 'reason' => 'Duplicate cash-in',
        'requested_by' => $requester->id, 'status' => 'pending', 'decided_by' => null, 'decided_at' => null,
        'idempotency_key' => 'matrix-request-1', 'expires_at' => now()->addHours(72), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $flag = DB::table('fraud_flags')->insertGetId([
        'ulid' => strtolower((string) Str::ulid()), 'kind' => 'pair_trading', 'user_id' => $world['tier2']->id, 'other_user_id' => $world['plain']->id,
        'details' => json_encode(['task_ulids' => []]), 'status' => 'open', 'dedupe_key' => 'matrix-flag-1', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $frozen = T::poster(0);
    WF::freezeCashOut($frozen);
    $frozenFlag = DB::table('fraud_flags')->insertGetId([
        'ulid' => strtolower((string) Str::ulid()), 'kind' => 'pair_trading', 'user_id' => $frozen->id, 'other_user_id' => T::poster(0)->id,
        'details' => json_encode(['task_ulids' => []]), 'status' => 'open', 'dedupe_key' => 'matrix-flag-2', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $word = ModerationWord::factory()->create(['word' => 'matrixword', 'language' => 'en', 'action' => 'review']);
    $staffTarget = AF::staff('moderator');
    $inactiveStaff = AF::staff('moderator', active: false);

    return $world + [
        'funded' => $funded,
        'request' => DB::table('adjustment_requests')->where('id', $request)->first(),
        'flag' => DB::table('fraud_flags')->where('id', $flag)->first(),
        'frozen' => $frozen,
        'frozenFlag' => DB::table('fraud_flags')->where('id', $frozenFlag)->first(),
        'word' => $word,
        'staffTarget' => $staffTarget,
        'inactiveStaff' => $inactiveStaff,
    ];
}

/**
 * [method, uri builder, body, ability, '8b']
 *
 * @return array<string, array{0: string, 1: Closure(array): string, 2: array<string, mixed>|Closure(array): array<string, mixed>, 3: string, 4: string}>
 */
function consoleRoutes8b(): array
{
    $r = 'Pilot review';

    return [
        'ledger' => ['GET', fn () => '/admin/ledger', [], 'money.view', '8b'],
        'ledger by user' => ['GET', fn ($w) => "/admin/ledger?user={$w['funded']->ulid}", [], 'money.view', '8b'],
        'cash-ins' => ['GET', fn () => '/admin/cash-ins', [], 'money.view', '8b'],
        'cash-outs' => ['GET', fn () => '/admin/cash-outs', [], 'money.view', '8b'],
        'failed payouts' => ['GET', fn () => '/admin/cash-outs?status=failed', [], 'money.view', '8b'],
        'adjustments' => ['GET', fn () => '/admin/adjustments', [], 'adjustments.request', '8b'],
        'adjustment form' => ['GET', fn ($w) => "/admin/adjustments/create?user={$w['funded']->ulid}", [], 'adjustments.request', '8b'],
        'adjustment request' => ['POST', fn () => '/admin/adjustments', fn ($w) => ['user' => $w['funded']->ulid, 'amount' => -100, 'reason' => 'Duplicate cash-in', 'idempotency_key' => 'matrix-adjust-1'], 'adjustments.request', '8b'],
        'adjustment approve' => ['POST', fn ($w) => "/admin/adjustments/{$w['request']->ulid}/approve", [], 'adjustments.approve', '8b'],
        'adjustment reject' => ['POST', fn ($w) => "/admin/adjustments/{$w['request']->ulid}/reject", ['reason' => $r], 'adjustments.approve', '8b'],
        'fraud flags' => ['GET', fn () => '/admin/fraud-flags', [], 'fraud.manage', '8b'],
        'fraud clear' => ['POST', fn ($w) => "/admin/fraud-flags/{$w['flag']->ulid}/clear", ['reason' => $r], 'fraud.manage', '8b'],
        'fraud mark actioned' => ['POST', fn ($w) => "/admin/fraud-flags/{$w['frozenFlag']->ulid}/action", fn ($w) => ['user' => $w['frozen']->ulid, 'reason' => $r], 'fraud.manage', '8b'],
        'cash-out freeze' => ['POST', fn ($w) => "/admin/users/{$w['plain']->ulid}/cash-out-freeze", ['reason' => $r], 'fraud.manage', '8b'],
        'cash-out unfreeze' => ['POST', fn ($w) => "/admin/users/{$w['frozen']->ulid}/cash-out-unfreeze", ['reason' => $r], 'fraud.manage', '8b'],
        'settings' => ['GET', fn () => '/admin/settings', [], 'settings.view', '8b'],
        'settings edit' => ['PUT', fn () => '/admin/settings/fees', ['value' => ['min' => 15], 'reason' => $r], 'settings.edit', '8b'],
        'words' => ['GET', fn () => '/admin/moderation-words', [], 'moderation_words.edit', '8b'],
        'word add' => ['POST', fn () => '/admin/moderation-words', ['word' => 'bagongsalita', 'language' => 'fil', 'action' => 'block', 'reason' => $r], 'moderation_words.edit', '8b'],
        'word change' => ['PUT', fn ($w) => "/admin/moderation-words/{$w['word']->id}", ['action' => 'block', 'reason' => $r], 'moderation_words.edit', '8b'],
        'word delete' => ['DELETE', fn ($w) => "/admin/moderation-words/{$w['word']->id}", ['reason' => $r], 'moderation_words.edit', '8b'],
        'categories' => ['GET', fn () => '/admin/categories', [], 'reference_data.edit', '8b'],
        'category add' => ['POST', fn () => '/admin/categories', ['key' => 'laundry', 'label_en' => 'Laundry', 'label_fil' => 'Labada', 'icon' => 'local_laundry_service', 'sort' => 7, 'active' => true, 'reason' => $r], 'reference_data.edit', '8b'],
        'category edit' => ['PUT', fn () => '/admin/categories/car_wash', ['sort' => 3, 'reason' => $r], 'reference_data.edit', '8b'],
        'barangays' => ['GET', fn () => '/admin/barangays', [], 'reference_data.edit', '8b'],
        'barangay add' => ['POST', fn () => '/admin/barangays', ['key' => 'bantayan', 'name' => 'Bantayan', 'lat' => 9.32, 'lng' => 123.29, 'radius_m' => 900, 'active' => true, 'reason' => $r], 'reference_data.edit', '8b'],
        'barangay edit' => ['PUT', fn () => '/admin/barangays/daro', ['radius_m' => 1000, 'reason' => $r], 'reference_data.edit', '8b'],
        'staff list' => ['GET', fn () => '/admin/staff', [], 'staff.manage', '8b'],
        'staff page' => ['GET', fn ($w) => "/admin/staff/{$w['staffTarget']->id}", [], 'staff.manage', '8b'],
        'staff create' => ['POST', fn () => '/admin/staff', ['name' => 'Lito Ramos', 'email' => 'lito@bayanihan.test', 'role' => 'moderator', 'reason' => $r], 'staff.manage', '8b'],
        'staff role' => ['PUT', fn ($w) => "/admin/staff/{$w['staffTarget']->id}", ['role' => 'admin', 'reason' => $r], 'staff.manage', '8b'],
        'staff deactivate' => ['POST', fn ($w) => "/admin/staff/{$w['staffTarget']->id}/deactivate", ['reason' => $r], 'staff.manage', '8b'],
        'staff reactivate' => ['POST', fn ($w) => "/admin/staff/{$w['inactiveStaff']->id}/reactivate", ['reason' => $r], 'staff.manage', '8b'],
        'staff 2FA reset' => ['POST', fn ($w) => "/admin/staff/{$w['staffTarget']->id}/reset-two-factor", ['reason' => $r], 'staff.manage', '8b'],
    ];
}

/**
 * The 8a world plus one valid target for every 9b payout action, with payments
 * live on the fake driver and the RecordingGateway answering every payout.
 *
 * @return array<string, mixed>
 */
function matrixWorld9b(): array
{
    $world = matrixWorld();
    config([
        'bayanihan.payments_live' => true,
        'bayanihan.payments.driver' => 'fake',
        'bayanihan.payments.fake.webhook_secret' => PF::SECRET,
        'bayanihan.payments.fake.fee_percent_tenths' => PF::FEE_TENTHS,
    ]);
    RecordingGateway::install();
    [$user, $account] = PF::tierTwoWithAccount(5000);
    $failed = fn () => PF::cashOutIn(CashOutStatus::Failed, $user, $account, 1000, ['failed_at' => now()->subMinutes(30), 'failure_reason' => 'account_invalid', 'attempt' => 1]);

    // The stuck payout's one unapplied event, so a reprocess has something to reopen (and logs it).
    DB::table('payment_webhooks')->insert([
        'provider' => 'fake', 'event_id' => 'evt_matrix_stuck', 'event_type' => 'payout.paid', 'signature_valid' => true,
        'payload' => json_encode(['id' => 'evt_matrix_stuck', 'type' => 'payout.paid', 'created' => now()->getTimestamp(), 'data' => ['ref' => 'rec_po_matrix_stuck', 'amount_centavos' => 1]]),
        'event_ref' => 'rec_po_matrix_stuck', 'processed_at' => now(), 'error' => 'unknown_ref', 'attempts' => 10, 'created_at' => now(),
    ]);

    return $world + [
        'retryable' => $failed(),
        'refundable' => $failed(),
        'releasable' => PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => 'provider_unavailable']),
        'stuck' => PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['outcome_unknown' => false, 'provider_ref' => 'rec_po_matrix_stuck', 'attempted_at' => now()->subHours(4)]),
    ];
}

/**
 * [method, uri builder, body, ability, '9b']
 *
 * @return array<string, array{0: string, 1: Closure(array): string, 2: array<string, mixed>, 3: string, 4: string}>
 */
function consoleRoutes9b(): array
{
    $r = ['reason' => 'Checked with the provider'];

    return [
        'settlements' => ['GET', fn () => '/admin/settlements', [], 'money.view', '9b'],
        'settlements by day' => ['GET', fn () => '/admin/settlements?day='.now('Asia/Manila')->subDays(2)->format('Y-m-d'), [], 'money.view', '9b'],
        'payout retry' => ['POST', fn ($w) => "/admin/cash-outs/{$w['retryable']->ulid}/retry", $r, 'payouts.manage', '9b'],
        'payout refund' => ['POST', fn ($w) => "/admin/cash-outs/{$w['refundable']->ulid}/refund", $r, 'payouts.manage', '9b'],
        'payout release' => ['POST', fn ($w) => "/admin/cash-outs/{$w['releasable']->ulid}/release", $r, 'payouts.manage', '9b'],
        'payout reprocess events' => ['POST', fn ($w) => "/admin/cash-outs/{$w['stuck']->ulid}/reprocess-events", $r, 'payouts.manage', '9b'],
    ];
}

/**
 * Every route, 8a, 8b and 9b.
 *
 * @return array<string, array<int, mixed>>
 */
function allConsoleRoutes(): array
{
    return consoleRoutes() + consoleRoutes8b() + consoleRoutes9b();
}

function is8b(string $route): bool
{
    return (allConsoleRoutes()[$route][4] ?? null) === '8b';
}

function is9b(string $route): bool
{
    return (allConsoleRoutes()[$route][4] ?? null) === '9b';
}

function worldFor(string $route): array
{
    return match (true) {
        is9b($route) => matrixWorld9b(),
        is8b($route) => matrixWorld8b(),
        default => matrixWorld(),
    };
}

function matrixState(string $route): array
{
    return match (true) {
        is9b($route) => AF::stateWith('cash_outs', 'ledger_entries', 'payment_webhooks')
            + ['dormant' => DB::table('users')->orderBy('id')->pluck('dormant_review_required_at', 'id')->all()],
        is8b($route) => AF::stateWith('adjustment_requests', 'fraud_flags', 'settings', 'moderation_words', 'categories', 'barangays', 'admin_users', 'ledger_entries') + ['frozen' => DB::table('wallets')->orderBy('user_id')->pluck('cash_out_frozen', 'user_id')->all()],
        default => AF::state(),
    };
}

function hitRoute(?AdminUser $staff, string $route, array $world): TestResponse
{
    [$method, $uri, $body] = allConsoleRoutes()[$route];
    $body = $body instanceof Closure ? $body($world) : $body;

    return match ($method) {
        'GET' => AF::get($staff, $uri($world)),
        'POST' => AF::post($staff, $uri($world), $body),
        default => AF::send($staff, $method, $uri($world), $body),
    };
}

dataset('route × role', function () {
    foreach (array_keys(allConsoleRoutes()) as $route) {
        foreach (AF::ROLES as $role) {
            yield "{$role}: {$route}" => [$route, $role];
        }
    }
});

it('names every 8a route it checks', function () {
    $paths = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->uri())->filter(fn ($uri) => str_starts_with($uri, 'admin'))->values();

    foreach (['admin/verifications/{', 'admin/disputes/{', 'admin/reports/{', 'admin/tasks/{', 'admin/users/{', 'admin/logs'] as $prefix) {
        expect($paths->contains(fn ($uri) => str_starts_with($uri, $prefix)))->toBeTrue("No route under {$prefix}");
    }
});

it('names every 8b route it checks', function () {
    $paths = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->uri())->filter(fn ($uri) => str_starts_with($uri, 'admin'))->values();

    foreach (['admin/ledger', 'admin/cash-ins', 'admin/cash-outs', 'admin/adjustments', 'admin/fraud-flags', 'admin/settings', 'admin/moderation-words', 'admin/categories', 'admin/barangays', 'admin/staff'] as $prefix) {
        expect($paths->contains(fn ($uri) => str_starts_with($uri, $prefix)))->toBeTrue("No route under {$prefix}");
    }
});

it('names every 9b route it checks', function () {
    $paths = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->uri())->filter(fn ($uri) => str_starts_with($uri, 'admin'))->values();

    foreach (['admin/settlements', 'admin/cash-outs/{'] as $prefix) {
        expect($paths->contains(fn ($uri) => str_starts_with($uri, $prefix)))->toBeTrue("No route under {$prefix}");
    }
});

it('follows the role matrix (:dataset)', function (string $route, string $role) {
    $world = worldFor($route);
    [$method, , , $ability] = allConsoleRoutes()[$route];
    $allowed = AF::may($role, $ability);
    $staff = AF::staff($role);
    $before = matrixState($route);

    $response = hitRoute($staff, $route, $world);

    if (! $allowed) {
        AF::assertForbidden($response);
        expect(matrixState($route))->toBe($before);

        return;
    }

    if ($method === 'GET') {
        $response->assertOk();
    } else {
        $response->assertRedirect();
        $response->assertSessionHasNoErrors();
        expect(DB::table('admin_logs')->where('action', '!=', 'sensitive_view')->count())->toBe(1);
    }
})->with('route × role');

it('sends a staff member without confirmed 2FA to setup and writes nothing (:dataset)', function (string $route) {
    $world = worldFor($route);
    $staff = AF::staff('owner', twoFactor: false);
    $before = matrixState($route);

    AF::assertRedirectsToSetup(hitRoute($staff, $route, $world));

    expect(matrixState($route))->toBe($before)
        ->and(AF::sensitiveViews())->toBe(0);
})->with(array_keys(allConsoleRoutes()));

it('signs out an inactive staff member and writes nothing (:dataset)', function (string $route) {
    $world = worldFor($route);
    $staff = AF::staff('owner', active: false);
    $before = matrixState($route);

    AF::assertRedirectsToLogin(hitRoute($staff, $route, $world));

    expect(matrixState($route))->toBe($before)
        ->and(AF::signedInId())->toBeNull();
})->with(array_keys(allConsoleRoutes()));

it('sends a guest to the login page (:dataset)', function (string $route) {
    $world = worldFor($route);
    AF::signOut();

    AF::assertRedirectsToLogin(hitRoute(null, $route, $world));
})->with(array_keys(allConsoleRoutes()));

it('sends an app user, by session or by token, to the login page (:dataset)', function (string $route) {
    $world = worldFor($route);
    $user = User::factory()->tier2()->create();

    $this->withSession([app('auth')->guard('web')->getName() => $user->id]);
    AF::assertRedirectsToLogin(hitRoute(null, $route, $world));

    session()->forget(app('auth')->guard('web')->getName());
    $this->withToken(AuthFixtures::token($user));
    AF::assertRedirectsToLogin(hitRoute(null, $route, $world));
})->with(array_keys(allConsoleRoutes()));
