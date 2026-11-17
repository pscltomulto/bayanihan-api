<?php

use App\Enums\CashOutStatus;
use App\Enums\Tier;
use App\Enums\VerificationStatus;
use App\Jobs\DispatchRequestedCashOuts;
use App\Jobs\ProcessCashOut;
use App\Models\CashOut;
use App\Models\PayoutAccount;
use App\Models\User;
use App\Models\Verification;
use App\Services\Admin\FraudService;
use App\Services\Admin\UserAdminService;
use App\Services\CashOutService;
use App\Services\LedgerAuditor;
use App\Services\VerificationService;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;
use Tests\Support\WalletFixtures as WF;

/*
| Fix round 3 (9a), owner decision O6: a user stamped for re-verification
| whose FIRST ID check is approved (no identity on file to compare) is a
| dormant account. The review page, the ID queue and the sensitive_view and
| approval logs say so with the points it holds, and the approval marks
| users.dormant_review_required_at. While the mark stands, the claim holds
| every cash-out of theirs as dormant_review — never sent, points pending —
| and no replay, sweeper, unfreeze or reinstatement releases it; staff
| release or refund it from the 9b console, which clears the mark.
|
| Owner decision O7 (2026-11-17): the "holds N points" figure is for owner
| and admin only. A moderator's review page carries the dormant label with
| points null, and no log reason carries the amount at all (moderators read
| the audit log): sensitive_view and verify_approve say "dormant account,
| first ID check" only. Review R3: LedgerAuditor reports nothing for a held
| dormant_review cash-out.
*/

beforeEach(function () {
    PF::boot('wallet.cash-outs.store');
    Storage::fake('private');
    $this->gateway = RecordingGateway::install();
});

/**
 * A tier 1 user holding $points, stamped, with a pending first ID check.
 *
 * @return array{0: User, 1: Verification}
 */
function dormantPending(int $points = 2000): array
{
    $user = PF::tierOne($points);
    $user->forceFill(['reverify_required_at' => now()->subHour()])->save();
    $verification = Verification::factory()->for($user)->create(['created_at' => now()->subMinutes(30)]);

    return [$user->fresh(), $verification];
}

/**
 * The dormant user approved, with a payout account past its cooldown.
 *
 * @return array{0: User, 1: Verification, 2: PayoutAccount}
 */
function dormantApproved(int $points = 2000): array
{
    [$user, $verification] = dormantPending($points);
    app(VerificationService::class)->approve($verification, AF::staff('admin'), 'Juan Dela Cruz', '1990-01-01');
    $user = $user->fresh();

    return [$user, $verification, PF::account($user)];
}

it('flags a dormant first ID check on the review page with the points held for :dataset, and logs no amount', function (string $role) {
    [$user, $verification] = dormantPending(2000);

    $props = AF::props(AF::get(AF::staff($role), "/admin/verifications/{$user->ulid}"));

    expect($props['dormant'])->toBe(['points' => 2000])
        ->and($props['stored_identity'])->toBeNull();
    $log = AF::logs('sensitive_view')->sole();
    expect($log->subject_id)->toBe($verification->id)
        ->and($log->reason)->toContain('dormant account, first ID check')
        ->not->toContain('holds')
        ->not->toContain('2000');
})->with(['owner', 'admin']);

it('shows a moderator the dormant label without the points held (O7)', function () {
    [$user] = dormantPending(2000);

    $response = AF::get(AF::staff('moderator'), "/admin/verifications/{$user->ulid}");
    $props = AF::props($response);

    expect($props['dormant'])->toBe(['points' => null])
        ->and(AF::propsJson($response))->not->toContain('"points":2000');
    expect(AF::logs('sensitive_view')->sole()->reason)->toContain('dormant account, first ID check')->not->toContain('2000');
});

it('labels a dormant first check in a moderator\'s ID queue without the points held (O7)', function () {
    [$dormant] = dormantPending(2000);

    $response = AF::get(AF::staff('moderator'), '/admin/verifications');
    $row = collect(AF::listOf(AF::props($response), 'verifications'))->firstWhere('ulid', $dormant->ulid);

    expect($row['dormant'] ?? null)->toBeTrue()
        ->and($row['dormant_points'] ?? null)->toBeNull()
        ->and(collect($row)->flatten()->contains(fn ($value) => $value === 2000))->toBeFalse();
});

it('does not flag a compared re-verification or a plain first check as dormant', function () {
    [$reverifying] = PF::tierTwoWithAccount(2000);
    $reverifying->forceFill(['reverify_required_at' => now()->subHour()])->save();
    Verification::factory()->for($reverifying)->create(['created_at' => now()->subMinutes(30)]);
    $first = PF::tierOne(500);
    Verification::factory()->for($first)->create();

    foreach ([$reverifying, $first] as $user) {
        $props = AF::props(AF::get(AF::staff('moderator'), "/admin/verifications/{$user->ulid}"));
        expect($props['dormant'])->toBeNull();
    }
    expect(AF::logs('sensitive_view')->every(fn ($log) => ! str_contains($log->reason, 'dormant')))->toBeTrue();
});

it('labels a dormant first check in the ID queue apart from a compared re-verification', function () {
    [$dormant] = dormantPending();
    [$reverifying] = PF::tierTwoWithAccount(2000);
    $reverifying->forceFill(['reverify_required_at' => now()->subHour()])->save();
    Verification::factory()->for($reverifying)->create(['created_at' => now()->subMinutes(30)]);

    $rows = collect(AF::listOf(AF::props(AF::get(AF::staff('moderator'), '/admin/verifications')), 'verifications'));

    expect($rows->firstWhere('ulid', $dormant->ulid)['dormant'] ?? null)->toBeTrue()
        ->and($rows->firstWhere('ulid', $reverifying->ulid)['dormant'] ?? null)->toBeFalse()
        ->and($rows->firstWhere('ulid', $reverifying->ulid)['reverification'] ?? null)->toBeTrue();
});

it('marks the user for dormant review on approval and says so in the approval log', function () {
    $this->freezeSecond();
    [$user, $verification] = dormantPending(2000);

    app(VerificationService::class)->approve($verification, AF::staff('admin'), 'Juan Dela Cruz', '1990-01-01');

    $user = $user->fresh();
    expect($verification->fresh()->status)->toBe(VerificationStatus::Approved)
        ->and($user->tier)->toBe(Tier::IdVerified)
        ->and($user->reverify_required_at)->toBeNull()
        ->and($user->dormant_review_required_at?->equalTo(now()))->toBeTrue();
    $log = AF::logs('verify_approve')->sole();
    expect($log->reason)->toContain('dormant account, first ID check')
        ->not->toContain('holds')
        ->not->toContain('2000')
        ->and($log->after)->toMatchArray(['dormant_review' => true])
        ->and((string) json_encode($log->after))->not->toContain('2000');
});

it('holds the first cash-out after a dormant approval as dormant_review, sends nothing and keeps the points pending', function () {
    [$user, , $account] = dormantApproved(2000);

    PF::cashOut($user, 1000, $account, 'dormant-key-1')->assertCreated();

    $cashOut = CashOut::query()->where('user_id', $user->id)->sole();
    expect($cashOut->status)->toBe(CashOutStatus::Held)
        ->and($cashOut->held_reason)->toBe(CashOutService::HELD_DORMANT_REVIEW)
        ->and($this->gateway->payouts)->toBe([])
        ->and(PF::balances($user))->toBe(['available' => 1000, 'locked' => 0, 'pending_cash_out' => 1000]);
    PF::assertLedgerClean();
});

it('keeps a dormant_review hold through a replay, the job, the sweeper and a second request', function () {
    [$user, , $account] = dormantApproved(3000);
    PF::cashOut($user, 1000, $account, 'dormant-key-2')->assertCreated();
    $cashOut = CashOut::query()->where('user_id', $user->id)->sole();

    PF::cashOut($user, 1000, $account, 'dormant-key-2')->assertOk();
    app()->call([new ProcessCashOut($cashOut->fresh()), 'handle']);
    $this->travel(DispatchRequestedCashOuts::MIN_AGE_MINUTES + 1)->minutes();
    app()->call([new DispatchRequestedCashOuts, 'handle']);

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Held)
        ->and($cashOut->fresh()->held_reason)->toBe(CashOutService::HELD_DORMANT_REVIEW)
        ->and($this->gateway->payouts)->toBe([]);
    PF::assertLedgerClean();
});

it('holds a requested cash-out of a marked user found by the sweeper', function () {
    [$user, , $account] = dormantApproved(2000);
    $cashOut = PF::requestedCashOut($user, $account, 1000);
    $this->travel(DispatchRequestedCashOuts::MIN_AGE_MINUTES + 1)->minutes();

    app()->call([new DispatchRequestedCashOuts, 'handle']);

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Held)
        ->and($cashOut->fresh()->held_reason)->toBe(CashOutService::HELD_DORMANT_REVIEW)
        ->and($this->gateway->payouts)->toBe([]);
});

it('does not release a dormant_review hold on unfreeze, and holds a released frozen cash-out for dormant review', function () {
    [$user, , $account] = dormantApproved(3000);
    $dormantHold = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => CashOutService::HELD_DORMANT_REVIEW]);
    $frozenHold = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => CashOutService::HELD_FROZEN]);
    $staff = AF::staff('admin');
    app(FraudService::class)->freezeCashOut($staff, $user, 'Checking a reported chargeback');

    app(FraudService::class)->unfreezeCashOut($staff, $user->fresh(), 'Chargeback cleared');

    foreach ([$dormantHold, $frozenHold] as $cashOut) {
        expect($cashOut->fresh()->status)->toBe(CashOutStatus::Held)
            ->and($cashOut->fresh()->held_reason)->toBe(CashOutService::HELD_DORMANT_REVIEW);
    }
    expect($this->gateway->payouts)->toBe([]);
    PF::assertLedgerClean();
});

it('does not release a dormant_review hold on reinstatement, and holds a released suspended cash-out for dormant review', function () {
    [$user, , $account] = dormantApproved(3000);
    $dormantHold = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => CashOutService::HELD_DORMANT_REVIEW]);
    $suspendedHold = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => CashOutService::HELD_SUSPENDED]);
    $staff = AF::staff('admin');
    app(UserAdminService::class)->suspend($staff, $user, 'Reported for no-shows');

    app(UserAdminService::class)->reinstate($staff, $user->fresh(), 'Cleared after a call');

    foreach ([$dormantHold, $suspendedHold] as $cashOut) {
        expect($cashOut->fresh()->status)->toBe(CashOutStatus::Held)
            ->and($cashOut->fresh()->held_reason)->toBe(CashOutService::HELD_DORMANT_REVIEW);
    }
    expect($this->gateway->payouts)->toBe([]);
    PF::assertLedgerClean();
});

it('sends the cash-out of a user without the mark', function () {
    dormantApproved(2000);
    [$other, $account] = PF::tierTwoWithAccount(2000);

    PF::cashOut($other, 1000, $account)->assertCreated();

    expect(CashOut::query()->where('user_id', $other->id)->sole()->status)->not->toBe(CashOutStatus::Held)
        ->and($this->gateway->payouts)->toHaveCount(1)
        ->and($other->fresh()->dormant_review_required_at)->toBeNull();
    PF::assertLedgerClean();
});

it('does not mark a compared re-verification, so its next cash-out is sent', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $user->forceFill(['legal_name' => 'Rosa Maria Dumaguete', 'birth_date' => '1994-03-15', 'reverify_required_at' => now()->subHour()])->save();
    $account->forceFill(['account_name' => 'Rosa Maria Dumaguete'])->save();
    $verification = Verification::factory()->for($user)->create(['created_at' => now()->subMinutes(30)]);

    app(VerificationService::class)->approve($verification, AF::staff('admin'), 'Rosa Maria Dumaguete', '1994-03-15');

    expect($user->fresh()->dormant_review_required_at)->toBeNull()
        ->and(AF::logs('verify_approve')->sole()->reason)->not->toContain('dormant');
    PF::cashOut($user->fresh(), 1000, $account)->assertCreated();
    expect(CashOut::query()->where('user_id', $user->id)->sole()->status)->not->toBe(CashOutStatus::Held)
        ->and($this->gateway->payouts)->toHaveCount(1);
});

it('keeps the points of a held dormant cash-out pending in the wallet', function () {
    [$user, , $account] = dormantApproved(2000);
    PF::cashOut($user, 2000, $account)->assertCreated();

    expect(WF::wallet($user)->pending_cash_out)->toBe(2000)
        ->and(WF::wallet($user)->available)->toBe(0);
    PF::assertLedgerClean();
});

it('finds no ledger discrepancy with a held dormant_review cash-out (R3)', function () {
    [$user, , $account] = dormantApproved(3000);
    PF::cashOut($user, 1000, $account)->assertCreated();
    $held = CashOut::query()->where('user_id', $user->id)->sole();

    expect($held->status)->toBe(CashOutStatus::Held)
        ->and($held->held_reason)->toBe(CashOutService::HELD_DORMANT_REVIEW)
        ->and(app(LedgerAuditor::class)->check())->toBe([]);
});
