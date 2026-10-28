<?php

use App\Enums\StandingReason;
use App\Models\User;
use App\Notifications\StandingLowered;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;

it('writes a standing_lowered row with exactly the standing notice keys', function () {
    $user = User::factory()->create();

    $user->notify(new StandingLowered(StandingReason::WorkerDropout, 80, '01JBF6Q2M8R4T6V8X0Z2B4D6F8'));

    $row = DB::table('notifications')->sole();
    $data = json_decode($row->data, true);
    expect($row->type)->toBe('standing_lowered')
        ->and($row->notifiable_type)->toBe('user')
        ->and((int) $row->notifiable_id)->toBe($user->id)
        ->and(array_keys($data))->toEqualCanonicalizing(A::STANDING_NOTICE_KEYS)
        ->and($data['kind'])->toBe('standing_lowered')
        ->and($data['reason'])->toBe('worker_dropout')
        ->and($data['standing'])->toBe(80)
        ->and($data['task_ulid'])->toBe('01JBF6Q2M8R4T6V8X0Z2B4D6F8')
        ->and($data['title'])->toBe('Standing lowered');
});

it('says what the poster did in the body, with the new standing', function () {
    $user = User::factory()->create();

    $user->notify(new StandingLowered(StandingReason::PosterCancelled, 90, '01JBF6Q2M8R4T6V8X0Z2B4D6F8'));

    $data = json_decode((string) DB::table('notifications')->value('data'), true);
    expect($data['body'])->toBe('You cancelled a task people had applied to. Your standing is now 90 of 100.')
        ->and($data['reason'])->toBe('poster_cancelled');
});

it('says what the worker did in the body, with the new standing', function () {
    $user = User::factory()->create();

    $user->notify(new StandingLowered(StandingReason::WorkerDropout, 70, '01JBF6Q2M8R4T6V8X0Z2B4D6F8'));

    expect(json_decode((string) DB::table('notifications')->value('data'), true)['body'])
        ->toBe('You dropped out of a task after being picked. Your standing is now 70 of 100.');
});

it('accepts a null task ulid', function () {
    $user = User::factory()->create();

    $user->notify(new StandingLowered(StandingReason::WorkerDropout, 0, null));

    $data = json_decode((string) DB::table('notifications')->value('data'), true);
    expect($data['task_ulid'])->toBeNull()
        ->and($data['standing'])->toBe(0)
        ->and(array_keys($data))->toEqualCanonicalizing(A::STANDING_NOTICE_KEYS);
});

it('never calls standing points in the title or the body (:dataset)', function (string $reason) {
    $user = User::factory()->create();

    $user->notify(new StandingLowered(StandingReason::from($reason), 80, null));

    $data = json_decode((string) DB::table('notifications')->value('data'), true);
    expect(strtolower($data['title'].' '.$data['body']))->not->toContain('point');
})->with(['poster_cancelled', 'worker_dropout']);

it('is queued after commit', function () {
    $notice = new StandingLowered(StandingReason::WorkerDropout, 80, null);

    expect($notice)->toBeInstanceOf(ShouldQueue::class)
        ->and($notice->afterCommit)->toBeTrue();
});

it('writes no row when the surrounding transaction rolls back', function () {
    $user = User::factory()->create();

    try {
        DB::transaction(function () use ($user) {
            $user->notify(new StandingLowered(StandingReason::WorkerDropout, 80, null));

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(DB::table('notifications')->count())->toBe(0);
});
