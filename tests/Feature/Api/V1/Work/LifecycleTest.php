<?php

use App\Enums\TaskStatus;
use App\Jobs\AutoReleaseTasks;
use App\Jobs\SendAutoReleaseWarnings;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 18, the BUILD_PLAN "done when": a whole task from posting to
| payout through HTTP, with only the clock and the jobs driven by the test.
| Expected values are worked out here: 300 points, fee max(intdiv(300 * 5,
| 100), 10) = 15, so Ben receives 285; standings +2 each (90 -> 92, 96 -> 98);
| version = 4 (accept, start, proof, complete) from 0.
*/

beforeEach(fn () => W::boot());

function runJobNow(string $job): void
{
    app()->call([new $job, 'handle']);
}

/**
 * Ana posts, Ben applies and is accepted, starts near the pin with a before
 * photo, they chat both ways and Ben reports the work done.
 *
 * @return array{ana: User, ben: User, task: Task}
 */
function lifecycleUntilProof(bool $photosRequired = true, bool $withPhotos = true): array
{
    $ana = T::poster(1000);
    $ana->forceFill(['display_name' => 'Ana'])->save();
    A::setStanding($ana, 90);
    $ben = A::worker(standing: 96);
    $ben->forceFill(['display_name' => 'Ben'])->save();
    W::devices($ben, 2);

    $ulid = T::post($ana, T::payload(['title' => 'Car wash sa Piapi', 'points' => 300, 'proof_photos_required' => $photosRequired]))->assertCreated()->json('data.ulid');
    $task = Task::query()->where('ulid', $ulid)->sole();
    expect($task->fee)->toBe(15);

    test()->travel(1)->minutes();
    $application = A::apply($ben, $task)->assertCreated()->json('data.ulid');
    test()->travel(1)->minutes();
    A::accept($ana, $application)->assertOk();
    test()->travel(1)->minutes();
    W::startNear($ben, $task, 45, $withPhotos ? ['before_photos' => W::photos(1)] : [])->assertOk();
    test()->travel(1)->minutes();
    $masked = W::say($ben, $task, 'Andito na po. Text 0917 000 1234 kung kailangan.')->assertCreated();
    expect($masked->json('data.body'))->toBe('Andito na po. Text [number hidden] kung kailangan.');
    test()->travel(1)->minutes();
    W::say($ana, $task, 'Sige, salamat Ben!')->assertCreated();
    test()->travel(1)->minutes();
    W::proof($ben, $task, $withPhotos ? ['photos' => W::photos(2), 'note' => 'Malinis na po.'] : [])->assertOk();

    return ['ana' => $ana->fresh(), 'ben' => $ben->fresh(), 'task' => $task->fresh()];
}

it('runs a task from posting to the automatic payout with exact balances, standings, counters and notifications', function () {
    $w = lifecycleUntilProof();
    $platform = WF::wallet(WF::platform())->available;
    $proofAt = $w['task']->proof_submitted_at->copy();
    expect($w['task']->auto_release_at->toIso8601ZuluString())->toBe($proofAt->copy()->addHours(24)->toIso8601ZuluString());

    $this->travelTo($proofAt->copy()->addHours(22)->addMinutes(5));
    runJobNow(SendAutoReleaseWarnings::class);
    expect(A::noticeCount($w['ana'], 'auto_release_soon'))->toBe(1);

    $this->travelTo($proofAt->copy()->addHours(24));
    runJobNow(AutoReleaseTasks::class);

    $task = $w['task']->fresh();
    expect($task->status)->toBe(TaskStatus::Completed)
        ->and($task->completed_by?->value)->toBe('auto_release')
        ->and($task->version)->toBe(4)
        ->and(WF::wallet($w['ana'])->available)->toBe(700)
        ->and(WF::wallet($w['ana'])->locked)->toBe(0)
        ->and(WF::wallet($w['ben'])->available)->toBe(285)
        ->and(WF::wallet($w['ben'])->lifetime_earned)->toBe(285)
        ->and(WF::wallet(WF::platform())->available)->toBe($platform + 15)
        ->and(DB::table('ledger_entries')->where('task_id', $task->id)->distinct()->count('group_ulid'))->toBe(2)
        ->and(A::standing($w['ana']))->toBe(92)
        ->and(A::standing($w['ben']))->toBe(98)
        ->and((int) W::stats($w['ben'])->tasks_done)->toBe(1)
        ->and(W::categoryDone($w['ben']))->toBe(1)
        ->and(DB::table('task_locations')->where('task_id', $task->id)->value('hidden_at'))->not->toBeNull();
    W::assertGroupsBalanced($task);
    W::assertLedgerClean();
    expect(Artisan::call('ledger:check'))->toBe(0);

    expect(W::noticeKinds($w['ana']))->toBe(['new_applicant', 'task_started', 'new_message', 'proof_submitted', 'auto_release_soon', 'completed'])
        ->and(W::noticeKinds($w['ben']))->toBe(['accepted', 'new_message', 'completed'])
        ->and(W::pushes($w['ana']))->toHaveCount(0)
        ->and(W::pushKinds($w['ben']))->toBe(['accepted', 'accepted', 'new_message', 'new_message', 'completed', 'completed']);

    foreach (['ana', 'ben'] as $who) {
        $list = W::notifications($w[$who])->assertOk();
        expect(array_column($list->json('data'), 'kind'))->toBe(array_reverse(W::noticeKinds($w[$who])))
            ->and($list->json('meta.unread_count'))->toBe(count(W::noticeKinds($w[$who])));
        expect(W::readNotifications($w[$who])->assertOk()->json('data.unread_count'))->toBe(0);
    }

    expect(W::show($w['ben'], $task)->assertOk()->json('data'))->toHaveKey('location');
    $this->travel(7)->days();
    $asBen = W::show($w['ben'], $task)->assertOk();
    expect($asBen->json('data'))->not->toHaveKey('location');
    T::assertNoExactPin($asBen);

    assertErrorShape(W::say($w['ben'], $task, 'Salamat ulit po!'), 409, 'CHAT_LOCKED');
    $chat = W::messages($w['ana'], $task)->assertOk();
    expect(array_column($chat->json('data'), 'body'))->toContain('Andito na po. Text [number hidden] kung kailangan.')
        ->and((string) $chat->getContent())->not->toContain('1234');
});

it('pays once when Ana confirms 3 hours after the proof, and the auto-release job later does nothing', function () {
    $w = lifecycleUntilProof();
    $proofAt = $w['task']->proof_submitted_at->copy();

    $this->travelTo($proofAt->copy()->addHours(3));
    W::confirm($w['ana'], $w['task'])->assertOk();
    $state = WF::state();

    $this->travelTo($proofAt->copy()->addHours(25));
    runJobNow(SendAutoReleaseWarnings::class);
    runJobNow(AutoReleaseTasks::class);

    $task = $w['task']->fresh();
    expect($task->completed_by?->value)->toBe('poster')
        ->and($task->version)->toBe(4)
        ->and(WF::state())->toBe($state)
        ->and(WF::wallet($w['ben'])->available)->toBe(285)
        ->and(W::settleGroups($task))->toBe(1)
        ->and(A::standing($w['ana']))->toBe(92)
        ->and(A::standing($w['ben']))->toBe(98)
        ->and(A::noticeCount($w['ana'], 'auto_release_soon'))->toBe(0)
        ->and(A::noticeCount($w['ben'], 'completed'))->toBe(1);
    W::assertLedgerClean();
});

it('auto-releases the same way when the poster did not ask for photos and the proof has none', function () {
    $w = lifecycleUntilProof(photosRequired: false, withPhotos: false);
    $proofAt = $w['task']->proof_submitted_at->copy();
    expect(DB::table('task_photos')->where('task_id', $w['task']->id)->count())->toBe(0)
        ->and($w['task']->proof_note)->toBeNull();

    $this->travelTo($proofAt->copy()->addHours(24));
    runJobNow(AutoReleaseTasks::class);

    $task = $w['task']->fresh();
    expect($task->status)->toBe(TaskStatus::Completed)
        ->and($task->completed_by?->value)->toBe('auto_release')
        ->and(WF::wallet($w['ana'])->available)->toBe(700)
        ->and(WF::wallet($w['ben'])->available)->toBe(285)
        ->and(A::standing($w['ben']))->toBe(98);
    W::assertLedgerClean();
});
