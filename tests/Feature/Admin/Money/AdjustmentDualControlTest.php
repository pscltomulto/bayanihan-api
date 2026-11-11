<?php

use App\Models\AdminUser;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Owner decision O3 (8b fix round 1): dual control on adjustments.
|
| - Over limits.adjustment_approval_over with no other eligible approver and
|   the target linked to ANY admin_users row (any role, active or not) → 409
|   ADJUSTMENT_NEEDS_APPROVER, nothing written. A target linked to nobody
|   still runs at once and the log says second_approval no_eligible_approver.
| - The limit test counts |amount| plus the same requester's adjustments to
|   the same user: executed in the last 24 hours, and still pending. Other
|   requesters' adjustments and older ones are not summed.
*/

beforeEach(function () {
    R::boot();
    $this->requester = AF::staff('admin');
    $this->user = T::poster(5000);
    AF::confirmPassword();
});

function dualRequest(AdminUser $staff, User $user, int $amount): TestResponse
{
    return AF::post($staff, '/admin/adjustments', [
        'user' => $user->ulid,
        'amount' => $amount,
        'reason' => 'Promo credit split for review',
        'idempotency_key' => 'adj-'.bin2hex(random_bytes(8)),
    ], '/admin/adjustments/create');
}

function dualState(): array
{
    return AF::stateWith('adjustment_requests', 'ledger_entries');
}

function dualGroups(User $user): int
{
    return DB::table('ledger_entries')->where('type', 'adjustment')->where('wallet_user_id', $user->id)->distinct()->count('group_ulid');
}

it('refuses an over-limit adjustment with no approver when the target is linked to a staff row, writing nothing (:dataset)', function (string $role, bool $active) {
    AF::staff($role, linked: $this->user, active: $active);
    $before = dualState();

    AF::assertFlashError(dualRequest($this->requester, $this->user, -1001), 'ADJUSTMENT_NEEDS_APPROVER');

    expect(dualState())->toBe($before);
})->with([
    'an active owner (not an approver: linked)' => ['owner', true],
    'an inactive moderator' => ['moderator', false],
]);

it('still runs at the limit for a staff-linked target with no approver', function () {
    AF::staff('owner', linked: $this->user);

    AF::assertFlashSuccess(dualRequest($this->requester, $this->user, -1000));

    expect(dualGroups($this->user))->toBe(1);
});

it('runs an over-limit adjustment alone for a target linked to nobody, and the log says so', function () {
    AF::assertFlashSuccess(dualRequest($this->requester, $this->user, -1500));

    expect(dualGroups($this->user))->toBe(1);
    $log = AF::assertLogged($this->requester, 'adjustment', $this->user, amount: -1500);
    expect($log->after['second_approval'] ?? null)->toBe('no_eligible_approver');
    W::assertLedgerClean();
});

it('sends the second half of a 600 + 600 split to one user within 24 hours for approval', function () {
    AF::staff('owner');

    AF::assertFlashSuccess(dualRequest($this->requester, $this->user, -600));
    AF::assertFlashSuccess(dualRequest($this->requester, $this->user, -600));

    expect(dualGroups($this->user))->toBe(1)
        ->and(DB::table('adjustment_requests')->where('status', 'pending')->pluck('amount')->map(fn ($a) => (int) $a)->all())->toBe([-600])
        ->and(AF::logs('adjustment_request')->sole()->after)->toMatchArray(['recent_24h' => 600]);
});

it('refuses the second half of a split with 409 when no approver exists and the target is staff-linked', function () {
    AF::staff('moderator', linked: $this->user);
    AF::assertFlashSuccess(dualRequest($this->requester, $this->user, -600));
    $before = dualState();

    AF::assertFlashError(dualRequest($this->requester, $this->user, -600), 'ADJUSTMENT_NEEDS_APPROVER');

    expect(dualState())->toBe($before);
});

it('counts the requester\'s pending requests to the user towards the limit', function () {
    AF::staff('owner');
    AF::assertFlashSuccess(dualRequest($this->requester, $this->user, -1500));

    AF::assertFlashSuccess(dualRequest($this->requester, $this->user, -10));

    expect(DB::table('adjustment_requests')->where('status', 'pending')->count())->toBe(2)
        ->and(dualGroups($this->user))->toBe(0);
});

it('does not sum another requester\'s adjustments', function () {
    AF::staff('owner');
    $other = AF::staff('admin');
    AF::assertFlashSuccess(dualRequest($other, $this->user, -600));

    AF::assertFlashSuccess(dualRequest($this->requester, $this->user, -600));

    expect(dualGroups($this->user))->toBe(2)
        ->and(DB::table('adjustment_requests')->count())->toBe(0);
});

it('does not sum the requester\'s adjustments to another user', function () {
    AF::staff('owner');
    AF::assertFlashSuccess(dualRequest($this->requester, T::poster(1000), -600));

    AF::assertFlashSuccess(dualRequest($this->requester, $this->user, -600));

    expect(dualGroups($this->user))->toBe(1)
        ->and(DB::table('adjustment_requests')->count())->toBe(0);
});

it('does not sum an adjustment executed more than 24 hours ago', function () {
    AF::staff('owner');
    AF::assertFlashSuccess(dualRequest($this->requester, $this->user, -600));
    $this->travel(24)->hours();
    $this->travel(1)->minutes();
    session()->forget('admin.last_seen_at');
    AF::assertFlashSuccess(dualRequest($this->requester, $this->user, -600));

    expect(dualGroups($this->user))->toBe(2)
        ->and(DB::table('adjustment_requests')->count())->toBe(0);
});

it('does not sum a rejected or expired request', function () {
    $owner = AF::staff('owner');
    AF::assertFlashSuccess(dualRequest($this->requester, $this->user, -1500));
    $rejected = DB::table('adjustment_requests')->sole();
    AF::assertFlashSuccess(AF::post($owner, "/admin/adjustments/{$rejected->ulid}/reject", ['reason' => 'Not needed'], '/admin/adjustments'));
    AF::actingAs($this->requester);
    AF::assertFlashSuccess(dualRequest($this->requester, $this->user, -1500));
    DB::table('adjustment_requests')->where('status', 'pending')->update(['expires_at' => now()->subMinute()]);

    AF::assertFlashSuccess(dualRequest($this->requester, $this->user, -500));

    expect(dualGroups($this->user))->toBe(1);
});

it('shows the requester\'s 24-hour total and whether the user is staff-linked on the form', function () {
    AF::staff('owner', linked: $this->user);
    AF::assertFlashSuccess(dualRequest($this->requester, $this->user, -300));

    $user = AF::props(AF::get($this->requester, "/admin/adjustments/create?user={$this->user->ulid}"))['user'];

    expect($user['recent_total'])->toBe(300)
        ->and($user['staff_linked'])->toBeTrue()
        ->and($user['second_approver'])->toBeFalse();
});
