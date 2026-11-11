<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;

/*
| Fix round 1 (8b) F5: posting an over-limit request again with its key is a
| replay that writes nothing; the success message says what became of the
| request (still waiting, approved, rejected or expired) instead of always
| "sent for a second approval".
*/

const REPLAY_KEY = 'adj-replay-flash-1';

beforeEach(function () {
    R::boot();
    $this->requester = AF::staff('admin');
    $this->approver = AF::staff('owner');
    $this->user = T::poster(2000);
    AF::confirmPassword();
});

function replayPost(): TestResponse
{
    return AF::post(test()->requester, '/admin/adjustments', [
        'user' => test()->user->ulid,
        'amount' => -1500,
        'reason' => 'Duplicate GCash cash-in on 2026-11-08, refunded by the provider',
        'idempotency_key' => REPLAY_KEY,
    ], '/admin/adjustments/create');
}

function replayFlash(TestResponse $response): string
{
    $response->assertRedirect()->assertSessionHasNoErrors();
    $flash = AF::props(AF::get(null, (string) $response->headers->get('Location')))['flash'] ?? [];
    expect($flash['error'] ?? null)->toBeNull()
        ->and($flash['success'] ?? null)->toBeString();

    return $flash['success'];
}

it('answers a replay with what became of the request (:dataset)', function (string $decision, string $says) {
    expect(replayFlash(replayPost()))->toContain('second approval');
    $ulid = (string) DB::table('adjustment_requests')->where('idempotency_key', REPLAY_KEY)->value('ulid');
    match ($decision) {
        'none' => null,
        'approve' => AF::post($this->approver, "/admin/adjustments/{$ulid}/approve", [], '/admin/adjustments')->assertRedirect(),
        'reject' => AF::post($this->approver, "/admin/adjustments/{$ulid}/reject", ['reason' => 'The provider already refunded it'], '/admin/adjustments')->assertRedirect(),
        'expire' => $this->travel(73)->hours(),
    };
    AF::confirmPassword();
    AF::signOut();
    $writes = AF::writes();
    $ledger = DB::table('ledger_entries')->count();

    expect(strtolower(replayFlash(replayPost())))->toContain($says)
        ->and(AF::writes())->toBe($writes)
        ->and(DB::table('ledger_entries')->count())->toBe($ledger);
})->with([
    'still pending' => ['none', 'second approval'],
    'approved' => ['approve', 'already approved'],
    'rejected' => ['reject', 'already rejected'],
    'expired' => ['expire', 'expired'],
]);
