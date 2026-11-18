<?php

use App\Models\AdminUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Fix round 1 (8b) E5: staff, settings and adjustment writes need a password
| confirmed in the last 15 minutes (the console's own window, not the 3-hour
| default). Without one the request is sent to the confirm-password page and
| nothing is written; within the window it runs; once the window has passed
| it is sent back to confirm.
|
| Phase 9b (decision 0009 Q10, #18): the cash-out freeze and dispute rulings
| need the same step-up; fix round 1 (J3) adds clearing a fraud flag and fix
| round 2 (K3) reinstating a user.
*/

const STEP_UP_CONFIRM_URL = '/admin/user/confirm-password';

beforeEach(function () {
    R::boot();
    $this->owner = AF::staff('owner');
    $this->member = AF::staff('moderator');
    $this->inactive = AF::staff('moderator', active: false);
    AF::staff('admin');
    $user = T::poster(3000);
    $this->user = $user;
    $this->freezable = T::poster(0);
    $this->suspended = T::poster(0);
    $this->suspended->forceFill(['status' => 'suspended', 'suspended_reason' => 'Scam'])->save();
    [$poster, $worker] = R::pair();
    $this->dispute = R::disputeRow(W::proofSubmitted($poster, $worker), ['status' => 'open', 'statement_worker' => 'Tapos na po.']);
    $this->request = DB::table('adjustment_requests')->where('id', DB::table('adjustment_requests')->insertGetId([
        'ulid' => strtolower((string) Str::ulid()), 'user_id' => $user->id, 'amount' => -1500, 'reason' => 'Duplicate cash-in',
        'requested_by' => AF::staff('admin')->id, 'status' => 'pending', 'idempotency_key' => 'step-up-1',
        'expires_at' => now()->addHours(72), 'created_at' => now(), 'updated_at' => now(),
    ]))->first();
    $this->flag = DB::table('fraud_flags')->where('id', DB::table('fraud_flags')->insertGetId([
        'ulid' => strtolower((string) Str::ulid()), 'kind' => 'pair_trading', 'user_id' => $poster->id, 'other_user_id' => $worker->id,
        'details' => json_encode(['task_ulids' => [], 'count' => 3]), 'status' => 'open', 'dedupe_key' => "pair_trading:{$poster->id}:{$worker->id}",
        'created_at' => now(), 'updated_at' => now(),
    ]))->first();
});

/**
 * @return array<string, array{0: string, 1: Closure(object): string, 2: array<string, mixed>|Closure(object): array<string, mixed>}>
 */
function stepUpRoutes(): array
{
    $r = 'Step-up check';

    return [
        'staff create' => ['POST', fn () => '/admin/staff', ['name' => 'Lito Ramos', 'email' => 'lito@bayanihan.test', 'role' => 'moderator', 'reason' => $r]],
        'staff role' => ['PUT', fn ($t) => "/admin/staff/{$t->member->id}", ['role' => 'admin', 'reason' => $r]],
        'staff deactivate' => ['POST', fn ($t) => "/admin/staff/{$t->member->id}/deactivate", ['reason' => $r]],
        'staff reactivate' => ['POST', fn ($t) => "/admin/staff/{$t->inactive->id}/reactivate", ['reason' => $r]],
        'staff 2FA reset' => ['POST', fn ($t) => "/admin/staff/{$t->member->id}/reset-two-factor", ['reason' => $r]],
        'staff password reset' => ['POST', fn ($t) => "/admin/staff/{$t->member->id}/password", ['reason' => $r]],
        'settings edit' => ['PUT', fn () => '/admin/settings/fees', ['value' => ['min' => 15], 'reason' => $r]],
        'adjustment create' => ['POST', fn () => '/admin/adjustments', fn ($t) => ['user' => $t->user->ulid, 'amount' => -100, 'reason' => $r, 'idempotency_key' => 'step-up-create']],
        'adjustment approve' => ['POST', fn ($t) => "/admin/adjustments/{$t->request->ulid}/approve", []],
        'adjustment reject' => ['POST', fn ($t) => "/admin/adjustments/{$t->request->ulid}/reject", ['reason' => $r]],
        // Q10 (decision 0009, 9b task 12): the freeze and dispute rulings join the step-up.
        'cash-out freeze' => ['POST', fn ($t) => "/admin/users/{$t->freezable->ulid}/cash-out-freeze", ['reason' => $r]],
        'dispute resolve' => ['POST', fn ($t) => "/admin/disputes/{$t->dispute->ulid}/resolve", ['outcome' => 'refund_poster', 'note' => 'Walang patunay na natapos ang trabaho.']],
        // Fix round 1 (9b) J3: clearing a fraud flag (any kind) can release a held payout.
        'fraud flag clear' => ['POST', fn ($t) => "/admin/fraud-flags/{$t->flag->ulid}/clear", ['reason' => $r]],
        // Fix round 2 (9b) K3: reinstating a user can release payouts held while suspended.
        'user reinstate' => ['POST', fn ($t) => "/admin/users/{$t->suspended->ulid}/reinstate", ['reason' => $r]],
    ];
}

function stepUpHit(AdminUser $staff, string $route): TestResponse
{
    [$method, $uri, $body] = stepUpRoutes()[$route];

    return AF::send($staff, $method, $uri(test()), $body instanceof Closure ? $body(test()) : $body, '/admin/staff');
}

function stepUpState(): array
{
    return AF::stateWith('admin_users', 'settings', 'adjustment_requests', 'ledger_entries', 'fraud_flags', 'cash_outs', 'users')
        + ['frozen' => DB::table('wallets')->orderBy('user_id')->pluck('cash_out_frozen', 'user_id')->all()];
}

dataset('step-up routes', fn () => array_keys(stepUpRoutes()));

it('sends an unconfirmed request to the confirm-password page and writes nothing (:dataset)', function (string $route) {
    $before = stepUpState();

    stepUpHit($this->owner, $route)->assertRedirect(STEP_UP_CONFIRM_URL);

    expect(stepUpState())->toBe($before);
})->with('step-up routes');

it('runs the request with a password confirmed within 15 minutes (:dataset)', function (string $route) {
    AF::actingAs($this->owner);
    AF::confirmPassword();
    $this->travel(14)->minutes();
    session()->forget('admin.last_seen_at');

    $response = stepUpHit($this->owner, $route);

    expect($response->headers->get('Location'))->not->toContain('confirm-password');
    $response->assertSessionHasNoErrors();
    expect(AF::writes())->toBe(1);
})->with('step-up routes');

it('asks again once 15 minutes have passed since the confirmation (:dataset)', function (string $route) {
    AF::actingAs($this->owner);
    AF::confirmPassword();
    $this->travel(16)->minutes();
    session()->forget('admin.last_seen_at');
    $before = stepUpState();

    stepUpHit($this->owner, $route)->assertRedirect(STEP_UP_CONFIRM_URL);

    expect(stepUpState())->toBe($before);
})->with('step-up routes');

it('returns to the page the form was on after the password is confirmed', function () {
    stepUpHit($this->owner, 'staff deactivate')->assertRedirect(STEP_UP_CONFIRM_URL);

    AF::post(null, STEP_UP_CONFIRM_URL, ['password' => AF::PASSWORD], STEP_UP_CONFIRM_URL)->assertRedirect('/admin/staff');

    expect(session('auth.password_confirmed_at'))->not->toBeNull();
    AF::assertFlashSuccess(stepUpHit($this->owner, 'staff deactivate'));
});

it('keeps an ordinary console write free of the step-up', function () {
    $user = T::poster(0);

    AF::assertFlashSuccess(AF::post($this->owner, "/admin/users/{$user->ulid}/notes", ['note' => 'Called about the delay.']));
});
