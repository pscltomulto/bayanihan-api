<?php

use App\Models\AdminUser;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;

/*
| Fix round 1 (8b) E10: a pending request is not approved once its
| requester is deactivated or demoted to a role that can't request
| adjustments (409 ADJUSTMENT_REQUESTER_INACTIVE, nothing written; it can
| still be rejected). A staff member still on a temporary password is not an
| eligible approver.
*/

beforeEach(function () {
    R::boot();
    $this->requester = AF::staff('admin');
    $this->approver = AF::staff('owner');
    $this->user = T::poster(3000);
    AF::confirmPassword();
});

function eligibleRequest(AdminUser $requester, User $user): object
{
    AF::assertFlashSuccess(AF::post($requester, '/admin/adjustments', [
        'user' => $user->ulid, 'amount' => -1500, 'reason' => 'Duplicate cash-in', 'idempotency_key' => 'adj-'.bin2hex(random_bytes(8)),
    ], '/admin/adjustments/create'));

    return DB::table('adjustment_requests')->where('status', 'pending')->sole();
}

it('refuses to approve a request whose requester is no longer able to request (:dataset)', function (array $change) {
    $request = eligibleRequest($this->requester, $this->user);
    DB::table('admin_users')->where('id', $this->requester->id)->update($change);
    $before = AF::stateWith('adjustment_requests', 'ledger_entries');

    AF::assertFlashError(AF::post($this->approver, "/admin/adjustments/{$request->ulid}/approve", [], '/admin/adjustments'), 'ADJUSTMENT_REQUESTER_INACTIVE');

    expect(AF::stateWith('adjustment_requests', 'ledger_entries'))->toBe($before)
        ->and(WF::wallet($this->user)->available)->toBe(3000);

    AF::assertFlashSuccess(AF::post($this->approver, "/admin/adjustments/{$request->ulid}/reject", ['reason' => 'Requester left'], '/admin/adjustments'));
    expect(DB::table('adjustment_requests')->where('id', $request->id)->value('status'))->toBe('rejected');
})->with([
    'deactivated' => [['active' => false]],
    'demoted to moderator' => [['role' => 'moderator']],
]);

it('does not count a staff member on a temporary password as an eligible approver', function () {
    DB::table('admin_users')->where('id', $this->approver->id)->update(['password_changed_at' => null]);

    AF::assertFlashSuccess(AF::post($this->requester, '/admin/adjustments', [
        'user' => $this->user->ulid, 'amount' => -1500, 'reason' => 'Duplicate cash-in', 'idempotency_key' => 'adj-temporary-1',
    ], '/admin/adjustments/create'));

    expect(DB::table('adjustment_requests')->count())->toBe(0)
        ->and(WF::wallet($this->user)->available)->toBe(1500);
    $log = AF::assertLogged($this->requester, 'adjustment', $this->user, amount: -1500);
    expect($log->after['second_approval'] ?? null)->toBe('no_eligible_approver');
});
