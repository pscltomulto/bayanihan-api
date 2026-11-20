<?php

use App\Http\Controllers\Api\V1\TaskController;
use App\Models\LedgerEntry;
use App\Models\Task;
use App\Models\TaskLocation;
use App\Models\User;
use App\Models\Verification;
use App\Services\VerificationService;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Phase 10 plan task 8, owner note O8 and Q2: posting a new task is refused
| while a dormant review is pending, or while a tier-2 account is stamped for
| re-verification. Tier-1 stamped accounts keep posting within the tier-1
| cap; tasks already open or assigned finish normally.
|
| Contract:
| - New App\Exceptions\Domain\AccountReviewPending: 409,
|   code ACCOUNT_REVIEW_PENDING, errors.reason = "dormant_review" (checked
|   first, whatever the tier) or "reverify_required" (tier 2 with
|   reverify_required_at set).
| - The gate runs in TaskService::create under the poster's row lock and
|   after the idempotency lookup: a replay of a post made before the stamp
|   answers 200 with the stored task.
| - A refused post leaves no task, no task_locations row, no ledger entry,
|   no change to the wallet and no tasks_posted bump.
| - MeResource adds can_post (bool) and post_blocked_reason
|   (null | "dormant_review" | "reverify_required"), the same two reasons as
|   the gate; can_post is false exactly when a reason is given. Other
|   refusals (tier 0, suspended) are not asserted here.
| - TaskController::store documents the 409 with `@response 409` carrying
|   ACCOUNT_REVIEW_PENDING.
*/

beforeEach(fn () => T::bootApi('tasks.store', 'me.show'));

function o8Poster(int $tier, ?string $mark = null, int $funds = 2000): User
{
    $user = T::poster($funds, $tier);

    if ($mark !== null) {
        $user->forceFill([$mark => now()->subDay()])->save();
    }

    return $user->fresh();
}

function o8AssertRefused(TestResponse $response, string $reason): void
{
    assertErrorShape($response, 409, 'ACCOUNT_REVIEW_PENDING');

    expect($response->json('errors.reason'))->toBe($reason)
        ->and($response->json('message'))->not->toBe('');
}

function o8Me(User $user): TestResponse
{
    return T::get($user, '/api/v1/me')->assertOk();
}

it('refuses a post from an account with a pending dormant review with 409 ACCOUNT_REVIEW_PENDING', function () {
    o8AssertRefused(T::post(o8Poster(2, 'dormant_review_required_at'), T::payload()), 'dormant_review');
});

it('leaves no task, pin, escrow or ledger row behind when the dormant review refuses a post', function () {
    $poster = o8Poster(2, 'dormant_review_required_at');
    $wallet = WF::wallet($poster);
    $ledger = LedgerEntry::query()->count();
    $posted = W::stats($poster)->tasks_posted;

    T::post($poster, T::payload())->assertStatus(409);

    $after = WF::wallet($poster);
    expect(Task::withTrashed()->where('poster_id', $poster->id)->count())->toBe(0)
        ->and(TaskLocation::query()->count())->toBe(0)
        ->and(LedgerEntry::query()->count())->toBe($ledger)
        ->and([$after->available, $after->locked])->toBe([$wallet->available, $wallet->locked])
        ->and(W::stats($poster)->tasks_posted)->toBe($posted);
});

it('refuses a post from a tier-1 account with a pending dormant review too', function () {
    o8AssertRefused(T::post(o8Poster(1, 'dormant_review_required_at'), T::payload()), 'dormant_review');
});

it('refuses a post from a tier-2 account stamped for re-verification', function () {
    o8AssertRefused(T::post(o8Poster(2, 'reverify_required_at'), T::payload()), 'reverify_required');
});

it('leaves no task or ledger row behind when the re-verification stamp refuses a post', function () {
    $poster = o8Poster(2, 'reverify_required_at');
    $ledger = LedgerEntry::query()->count();

    T::post($poster, T::payload())->assertStatus(409);

    expect(Task::withTrashed()->where('poster_id', $poster->id)->count())->toBe(0)
        ->and(LedgerEntry::query()->count())->toBe($ledger);
});

it('gives the dormant review as the reason when both marks are set', function () {
    $poster = o8Poster(2, 'reverify_required_at');
    $poster->forceFill(['dormant_review_required_at' => now()->subHour()])->save();

    o8AssertRefused(T::post($poster->fresh(), T::payload()), 'dormant_review');
});

it('refuses the first post of a tier-2 account returning after 90 idle days, stamped on that same request', function () {
    $poster = o8Poster(2);
    $poster->forceFill(['last_active_at' => now()->subDays(91)])->save();

    o8AssertRefused(T::post($poster->fresh(), T::payload()), 'reverify_required');

    expect($poster->fresh()->reverify_required_at)->not->toBeNull()
        ->and(Task::query()->where('poster_id', $poster->id)->count())->toBe(0);
});

it('lets a tier-1 stamped account post within the tier-1 cap', function () {
    $poster = o8Poster(1, 'reverify_required_at');

    T::post($poster, T::payload(['points' => 1000]))->assertCreated();

    expect(Task::query()->where('poster_id', $poster->id)->count())->toBe(1);
});

it('keeps the tier-1 cap, not the review refusal, for a tier-1 stamped account offering more', function () {
    assertErrorShape(T::post(o8Poster(1, 'reverify_required_at'), T::payload(['points' => 1001])), 422, 'POINTS_OVER_TIER_LIMIT');
});

it('lets a tier-2 account post again once its re-verification is approved', function () {
    $poster = o8Poster(2, 'reverify_required_at');
    T::post($poster, T::payload())->assertStatus(409);
    $verification = Verification::factory()->for($poster)->create(['created_at' => now()]);

    app(VerificationService::class)->approve($verification, AF::staff('admin'), (string) $poster->legal_name, $poster->birth_date->format('Y-m-d'));

    expect($poster->fresh()->reverify_required_at)->toBeNull();
    T::post($poster->fresh(), T::payload())->assertCreated();
});

it('lets an account post again once staff clear its dormant review', function () {
    $poster = o8Poster(2, 'dormant_review_required_at');
    T::post($poster, T::payload())->assertStatus(409);

    $poster->forceFill(['dormant_review_required_at' => null])->save();

    T::post($poster->fresh(), T::payload())->assertCreated();
});

it('answers a replay of a post made before the stamp with 200 and the stored task', function () {
    $poster = o8Poster(2);
    $payload = T::payload();
    $ulid = T::post($poster, $payload, 'o8-replay-key')->assertCreated()->json('data.ulid');

    $poster->forceFill(['dormant_review_required_at' => now()])->save();

    $replay = T::post($poster->fresh(), $payload, 'o8-replay-key')->assertOk();
    expect($replay->json('data.ulid'))->toBe($ulid)
        ->and(Task::query()->where('poster_id', $poster->id)->count())->toBe(1);
});

it('lets a stamped poster confirm an existing task and pays the dormant-review worker normally', function () {
    [$poster, $worker] = W::pair();
    $task = W::proofSubmitted($poster, $worker);
    $poster->forceFill(['tier' => 2, 'legal_name' => 'Ana Dela Cruz', 'birth_date' => '1990-01-01', 'reverify_required_at' => now()->subDay()])->save();
    $worker->forceFill(['dormant_review_required_at' => now()->subDay()])->save();
    $before = WF::wallet($worker)->available;

    W::confirm($poster->fresh(), $task)->assertOk();

    expect($task->fresh()->status->value)->toBe('completed')
        ->and(WF::wallet($worker)->available)->toBe($before + $task->points - $task->fee);
    W::assertGroupsBalanced($task);
});

// --- Me --------------------------------------------------------------------------------------

it('tells a clean tier-1 account it can post', function () {
    $me = o8Me(o8Poster(1));

    expect($me->json('data.can_post'))->toBeTrue()
        ->and($me->json())->toHaveKey('data.post_blocked_reason')
        ->and($me->json('data.post_blocked_reason'))->toBeNull();
});

it('tells a tier-1 stamped account it can still post', function () {
    $me = o8Me(o8Poster(1, 'reverify_required_at'));

    expect($me->json('data.can_post'))->toBeTrue()
        ->and($me->json('data.post_blocked_reason'))->toBeNull();
});

it('tells an account with a pending dormant review it cannot post, and why', function () {
    $me = o8Me(o8Poster(2, 'dormant_review_required_at'));

    expect($me->json('data.can_post'))->toBeFalse()
        ->and($me->json('data.post_blocked_reason'))->toBe('dormant_review');
});

it('tells a tier-2 stamped account it cannot post, and why', function () {
    $me = o8Me(o8Poster(2, 'reverify_required_at'));

    expect($me->json('data.can_post'))->toBeFalse()
        ->and($me->json('data.post_blocked_reason'))->toBe('reverify_required');
});

it('documents the 409 ACCOUNT_REVIEW_PENDING on the post endpoint', function () {
    $doc = (string) (new ReflectionMethod(TaskController::class, 'store'))->getDocComment();

    expect($doc)->toMatch('/@response 409 .*ACCOUNT_REVIEW_PENDING/');
});
