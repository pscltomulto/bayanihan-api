<?php

use App\Enums\TaskCancelReason;
use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Jobs\AutoReleaseTasks;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 13: the Phase 7 lifecycle through HTTP, with only the clock and
| the jobs driven by the test. 300 points, fee max(intdiv(300 * 5, 100), 10)
| = 15. A dispute freezes the escrow: Ana keeps 300 locked and Ben gets
| nothing until Phase 8; the only ledger group of the task is the lock.
*/

beforeEach(fn () => R::boot(...R::ROUTES));

/**
 * Ana (standing 90) posts "Car wash sa Piapi", Ben applies and is accepted.
 *
 * @return array{ana: User, ben: User, task: Task}
 */
function trustPosted(?User $ana = null): array
{
    if ($ana === null) {
        $ana = T::poster(1000);
        $ana->forceFill(['display_name' => 'Ana'])->save();
        A::setStanding($ana, 90);
    }

    $ben = A::worker();
    $ben->forceFill(['display_name' => 'Ben'])->save();

    $ulid = T::post($ana, T::payload(['title' => R::TITLE, 'points' => 300, 'proof_photos_required' => false]))->assertCreated()->json('data.ulid');
    $task = Task::query()->where('ulid', $ulid)->sole();
    expect($task->fee)->toBe(15);

    test()->travel(1)->minutes();
    $application = A::apply($ben, $task)->assertCreated()->json('data.ulid');
    test()->travel(1)->minutes();
    A::accept($ana, $application)->assertOk();

    return ['ana' => $ana->fresh(), 'ben' => $ben->fresh(), 'task' => $task->fresh()];
}

/**
 * @return array{ana: User, ben: User, task: Task}
 */
function trustUntilProof(): array
{
    $w = trustPosted();
    test()->travel(1)->minutes();
    W::startNear($w['ben'], $w['task'])->assertOk();
    test()->travel(30)->minutes();
    W::proof($w['ben'], $w['task'], ['note' => 'Malinis na po.'])->assertOk();

    return ['ana' => $w['ana'], 'ben' => $w['ben'], 'task' => $w['task']->fresh()];
}

it('freezes the escrow through a dispute: no payout at the auto-release time, Ben answers, both read it', function () {
    $w = trustUntilProof();
    $this->travel(3)->hours();

    $opened = R::dispute($w['ana'], $w['task'], ['photos' => W::photos(1)])->assertCreated();
    $dispute = $opened->json('data.ulid');
    expect($w['task']->fresh()->status)->toBe(TaskStatus::Disputed)
        ->and(A::noticeCount($w['ben'], 'dispute_opened'))->toBe(1);

    $this->travel(24)->hours();
    app()->call([new AutoReleaseTasks, 'handle']);
    expect($w['task']->fresh()->status)->toBe(TaskStatus::Disputed)
        ->and(W::settleGroups($w['task']))->toBe(0);

    R::statement($w['ben'], $dispute, ['statement' => 'Nilinis ko po ang buong kotse, may litrato po ako.', 'photos' => W::photos(2)])->assertOk();

    foreach ([$w['ana'], $w['ben']] as $viewer) {
        $data = R::showDispute($viewer, $dispute)->assertOk()->json('data');
        expect($data['status'])->toBe('open')
            ->and($data['statements']['poster'])->toBe(R::STATEMENT)
            ->and($data['statements']['worker'])->toBe('Nilinis ko po ang buong kotse, may litrato po ako.')
            ->and($data['evidence']['poster'])->toHaveCount(1)
            ->and($data['evidence']['worker'])->toHaveCount(2);
    }

    $task = $w['task']->fresh();
    expect(WF::wallet($w['ana'])->locked)->toBe(300)
        ->and(WF::wallet($w['ana'])->available)->toBe(700)
        ->and(WF::wallet($w['ben'])->available)->toBe(0)
        ->and(DB::table('ledger_entries')->where('task_id', $task->id)->distinct()->count('group_ulid'))->toBe(1)
        ->and($task->version)->toBe(4)
        ->and(A::standing($w['ana']))->toBe(90)
        ->and(A::standing($w['ben']))->toBe(100)
        ->and(R::disputesOpened($w['ana']))->toBe(1)
        ->and(W::messages($w['ben'], $task)->assertOk()->json('meta.locked_at'))->toBeNull();
    R::assertTaskTrustInvariants($task);
    W::assertLedgerClean();
    expect(Artisan::call('ledger:check'))->toBe(0);
});

it('reveals both ratings after a confirmed task and shows them on the profile, the list and a later application', function () {
    $w = trustUntilProof();
    W::confirm($w['ana'], $w['task'])->assertOk();

    R::rate($w['ana'], $w['task'], 5, 'Salamat, ang limpyo!')->assertCreated();
    expect(A::noticeCount($w['ben'], 'rate_reminder'))->toBe(1)
        ->and(R::ratingStats($w['ben'])['count'])->toBe(0);
    R::rate($w['ben'], $w['task'], 4, 'Mabait si Ana')->assertCreated();

    expect(R::ratingStats($w['ben']))->toBe(['avg' => '5.0', 'count' => 1, 'sum' => 5])
        ->and(R::ratingStats($w['ana']))->toBe(['avg' => '4.0', 'count' => 1, 'sum' => 4]);

    $list = R::userRatings(A::worker(), $w['ben'])->assertOk()->json('data');
    expect($list)->toHaveCount(1)
        ->and($list[0]['stars'])->toBe(5)
        ->and($list[0]['comment'])->toBe('Salamat, ang limpyo!')
        ->and($list[0]['from']['ulid'])->toBe($w['ana']->ulid);

    $next = T::post($w['ana'], T::payload(['title' => 'Linis ng bakuran', 'points' => 200]))->assertCreated()->json('data.ulid');
    A::apply($w['ben'], $next)->assertCreated();
    $card = A::applicants($w['ana'], $next)->assertOk()->json('data.0.worker');
    expect($card['rating_avg'])->toBe('5.0')
        ->and($card['rating_count'])->toBe(1);
    R::assertRatingInvariants();
});

it('lets Ana cancel alone 48 hours after the pick when Ben never started: refunded, no standing change', function () {
    $w = trustPosted();
    $this->travel(48 * 60 + 1)->minutes();

    T::cancel($w['ana'], $w['task'])->assertOk();

    $task = $w['task']->fresh();
    expect($task->status)->toBe(TaskStatus::Cancelled)
        ->and($task->cancel_reason)->toBe(TaskCancelReason::NoStart)
        ->and(WF::wallet($w['ana'])->available)->toBe(1000)
        ->and(WF::wallet($w['ana'])->locked)->toBe(0)
        ->and(T::ledgerGroups($task, 'refund'))->toBe(1)
        ->and(A::standing($w['ana']))->toBe(90)
        ->and(A::standing($w['ben']))->toBe(100)
        ->and(A::noticeCount($w['ben'], 'cancelled'))->toBe(1);
    R::assertTaskTrustInvariants($task);
    W::assertLedgerClean();
});

it('hides Carla\'s new task from the feed after three ID-verified neighbours report it as a scam, while Carla still sees it', function () {
    $carla = T::poster(1000);
    $carla->forceFill(['display_name' => 'Carla'])->save();
    $ulid = T::post($carla, T::payload(['title' => 'Bili ng load, bayad agad', 'points' => 100]))->assertCreated()->json('data.ulid');
    $viewer = A::worker();
    expect(array_column(T::get($viewer, '/api/v1/tasks')->assertOk()->json('data'), 'ulid'))->toContain($ulid);

    foreach (range(1, 3) as $i) {
        R::report(A::worker(2), 'task', $ulid, 'scam')->assertCreated();
    }

    $task = Task::query()->where('ulid', $ulid)->sole();
    expect($task->moderation)->toBe(TaskModeration::Hidden)
        ->and(array_column(T::get($viewer, '/api/v1/tasks')->assertOk()->json('data'), 'ulid'))->not->toContain($ulid)
        ->and(collect(T::get($carla, '/api/v1/me/tasks')->assertOk()->json('data'))->firstWhere('ulid', $ulid)['moderation'])->toBe('hidden')
        ->and(A::noticeCount($carla))->toBe(0)
        ->and(R::reportsReceived($carla))->toBe(3);
    assertErrorShape(W::show($viewer, $task), 404, 'NOT_FOUND');
});
