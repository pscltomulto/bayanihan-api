<?php

use App\Enums\CashInStatus;
use App\Enums\CashOutStatus;
use App\Services\LedgerAuditor;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\WalletFixtures as WF;

/*
| Plan task 11: LedgerAuditor (ledger:check) ties a cash-out's status to its
| pending net and its settlement group, and a cash-in that is not paid to
| having no credit:
|   requested | held | processing | failed  ⇒ pending net = points, no settlement group
|   reversed                                 ⇒ pending net 0 with one reversal group
|   paid                                     ⇒ pending net 0 with one completion group
|   pending | failed | expired cash-in       ⇒ no cash_in credit
| States are built through WalletService, then the status is set with a plain
| update to the one that contradicts the ledger.
*/

beforeEach(fn () => PF::boot());

function auditProblems(): array
{
    return app(LedgerAuditor::class)->check();
}

it('finds nothing wrong with a cash-out in each consistent state (:dataset)', function (CashOutStatus $status) {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::cashOutIn($status, $user, $account, 1000);

    if ($status === CashOutStatus::Reversed) {
        WF::service()->reverseCashOut($cashOut);
    }

    if ($status === CashOutStatus::Paid) {
        WF::service()->completeCashOut($cashOut);
    }

    expect(auditProblems())->toBe([]);
})->with(fn () => [CashOutStatus::Requested, CashOutStatus::Held, CashOutStatus::Processing, CashOutStatus::Failed, CashOutStatus::Reversed, CashOutStatus::Paid]);

it('reports a cash-out still :dataset after its points were returned', function (CashOutStatus $status) {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::requestedCashOut($user, $account, 1000);
    WF::service()->reverseCashOut($cashOut);
    $cashOut->forceFill(['status' => $status])->save();

    expect(auditProblems())->not->toBe([]);
})->with(fn () => [CashOutStatus::Requested, CashOutStatus::Held, CashOutStatus::Processing, CashOutStatus::Failed]);

it('reports a cash-out still :dataset after it was completed', function (CashOutStatus $status) {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::requestedCashOut($user, $account, 1000);
    WF::service()->completeCashOut($cashOut);
    $cashOut->forceFill(['status' => $status])->save();

    expect(auditProblems())->not->toBe([]);
})->with(fn () => [CashOutStatus::Requested, CashOutStatus::Held, CashOutStatus::Processing, CashOutStatus::Failed]);

it('reports a reversed cash-out whose points are still pending', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    PF::cashOutIn(CashOutStatus::Reversed, $user, $account, 1000);

    expect(auditProblems())->not->toBe([]);
});

it('reports a reversed cash-out settled by a completion instead of a reversal', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::requestedCashOut($user, $account, 1000);
    WF::service()->completeCashOut($cashOut);
    $cashOut->forceFill(['status' => CashOutStatus::Reversed])->save();

    expect(auditProblems())->not->toBe([]);
});

it('reports a :dataset cash-in that was credited', function (CashInStatus $status) {
    $user = PF::tierOne();
    $cashIn = WF::fund($user, 500);
    $cashIn->forceFill(['status' => $status, 'paid_at' => null])->save();

    expect(auditProblems())->not->toBe([]);
})->with([CashInStatus::Pending, CashInStatus::Failed, CashInStatus::Expired]);
