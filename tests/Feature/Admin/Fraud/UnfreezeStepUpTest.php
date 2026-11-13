<?php

use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;

/*
| Fix round 1 (9a) E10: unfreezing a user's cash-out releases held payouts,
| so it needs a password confirmed in the last 15 minutes, like adjustments.
*/

beforeEach(function () {
    R::boot();
    $this->admin = AF::staff('admin');
    $this->user = T::poster(500);
    WF::freezeCashOut($this->user);
});

function unfreezeHit(): TestResponse
{
    return AF::post(test()->admin, '/admin/users/'.test()->user->ulid.'/cash-out-unfreeze', ['reason' => 'Cleared after a call'], '/admin/fraud-flags');
}

it('sends an unconfirmed unfreeze to the confirm-password page and leaves the wallet frozen', function () {
    unfreezeHit()->assertRedirect('/admin/user/confirm-password');

    expect(WF::wallet($this->user)->cash_out_frozen)->toBeTrue()
        ->and(AF::writes())->toBe(0);
});

it('unfreezes with a password confirmed within 15 minutes', function () {
    AF::actingAs($this->admin);
    AF::confirmPassword();
    $this->travel(14)->minutes();
    session()->forget('admin.last_seen_at');

    AF::assertFlashSuccess(unfreezeHit());

    expect(WF::wallet($this->user)->cash_out_frozen)->toBeFalse();
});

it('asks again once 15 minutes have passed since the confirmation', function () {
    AF::actingAs($this->admin);
    AF::confirmPassword();
    $this->travel(16)->minutes();
    session()->forget('admin.last_seen_at');

    unfreezeHit()->assertRedirect('/admin/user/confirm-password');

    expect(WF::wallet($this->user)->cash_out_frozen)->toBeTrue();
});
