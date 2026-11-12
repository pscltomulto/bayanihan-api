<?php

use App\Enums\NotificationKind;
use App\Enums\StandingReason;
use App\Models\Device;
use App\Models\User;
use App\Notifications\Channels\FcmChannel;
use App\Notifications\NewSignIn;
use App\Notifications\StandingLowered;
use App\Notifications\TaskNotice;
use App\Services\Push\PushMessage;
use App\Services\Push\PushResult;
use App\Services\Push\PushSender;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\PushFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 5: every notification is written to the database and pushed over
| FCM after commit. The row never depends on the push.
*/

beforeEach(fn () => W::boot());

const PUSH_TASK_ULID = '01JBF6Q2M8R4T6V8X0Z2B4D6F8';

function noticeOfKind(NotificationKind $kind): Notification
{
    return match ($kind) {
        NotificationKind::StandingLowered => new StandingLowered(StandingReason::WorkerDropout, 90, PUSH_TASK_ULID),
        NotificationKind::NewSignIn => new NewSignIn('Pixel 8'),
        default => new TaskNotice($kind, 'Title of '.$kind->value, 'Body of '.$kind->value, PUSH_TASK_ULID),
    };
}

dataset('every kind', fn () => array_combine(
    array_map(fn (NotificationKind $kind) => $kind->value, NotificationKind::cases()),
    array_map(fn (NotificationKind $kind) => [$kind], NotificationKind::cases()),
));

it('has the 27 notification kinds of the plan, cancel_requested (Phase 7), account_warning (Phase 8) and payout_account_added (Phase 9) included', function () {
    expect(NotificationKind::cases())->toHaveCount(27)
        ->and(array_map(fn (NotificationKind $kind) => $kind->value, NotificationKind::cases()))->toContain('cancel_requested')
        ->and(array_map(fn (NotificationKind $kind) => $kind->value, NotificationKind::cases()))->toContain('account_warning')
        ->and(array_map(fn (NotificationKind $kind) => $kind->value, NotificationKind::cases()))->toContain('payout_account_added');
});

it('sends every notification on the database and FCM channels (:dataset)', function (NotificationKind $kind) {
    expect(noticeOfKind($kind)->via(User::factory()->create()))->toBe(['database', FcmChannel::class]);
})->with('every kind');

it('writes one row and pushes the same title and body to each of two devices (:dataset)', function (NotificationKind $kind) {
    $user = User::factory()->create();
    W::devices($user, 2);

    $user->notify(noticeOfKind($kind));

    $row = DB::table('notifications')->sole();
    $data = json_decode($row->data, true);
    $pushes = W::pushes($user);
    expect($row->type)->toBe($kind->value)
        ->and($pushes)->toHaveCount(2)
        ->and($pushes->pluck('token')->unique())->toHaveCount(2);

    foreach ($pushes as $push) {
        expect($push['message'])->toBeInstanceOf(PushMessage::class)
            ->and($push['message']->title)->toBe($data['title'])
            ->and($push['message']->body)->toBe($data['body'])
            ->and($push['message']->data['kind'])->toBe($kind->value)
            ->and($push['message']->data['notification_id'])->toBe($row->id);

        if ($kind === NotificationKind::NewSignIn) {
            expect($push['message']->data)->not->toHaveKey('task_ulid');
        } else {
            expect($push['message']->data['task_ulid'])->toBe(PUSH_TASK_ULID);
        }
    }
})->with('every kind');

it('keeps the database data keys of each notification class', function (NotificationKind $kind, array $keys) {
    $user = User::factory()->create();

    $user->notify(noticeOfKind($kind));

    expect(array_keys(json_decode((string) DB::table('notifications')->value('data'), true)))->toEqualCanonicalizing($keys);
})->with([
    'task notice' => [NotificationKind::Accepted, A::TASK_NOTICE_KEYS],
    'standing lowered' => [NotificationKind::StandingLowered, A::STANDING_NOTICE_KEYS],
    'new sign-in' => [NotificationKind::NewSignIn, ['kind', 'title', 'body']],
]);

it('writes the row and pushes nothing for a user without devices', function () {
    $user = User::factory()->create();
    W::devices(User::factory()->create(), 2);

    $user->notify(noticeOfKind(NotificationKind::Completed));

    expect(DB::table('notifications')->where('notifiable_id', $user->id)->count())->toBe(1)
        ->and(W::pushes())->toHaveCount(0);
});

it('keeps the database row when the push throws', function () {
    $user = User::factory()->create();
    W::devices($user, 1);
    app()->instance(PushSender::class, new class implements PushSender
    {
        public function send(Device $device, PushMessage $message): PushResult
        {
            throw new RuntimeException('push service down');
        }
    });

    rescue(fn () => $user->notify(noticeOfKind(NotificationKind::TaskStarted)), report: false);

    expect(DB::table('notifications')->where('notifiable_id', $user->id)->where('type', 'task_started')->count())->toBe(1);
});

it('writes nothing and pushes nothing when the surrounding transaction rolls back', function () {
    $user = User::factory()->create();
    W::devices($user, 2);

    try {
        DB::transaction(function () use ($user) {
            $user->notify(noticeOfKind(NotificationKind::Completed));

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(DB::table('notifications')->count())->toBe(0)
        ->and(W::pushes())->toHaveCount(0);
});

it('pushes after the surrounding transaction commits, not before', function () {
    $user = User::factory()->create();
    W::devices($user, 1);

    DB::transaction(function () use ($user) {
        $user->notify(noticeOfKind(NotificationKind::Completed));
        expect(W::pushes())->toHaveCount(0);
    });

    expect(W::pushes($user))->toHaveCount(1);
});

it('never puts the applicant note, a phone or the exact pin in the new_applicant push', function () {
    $task = A::task(T::poster(0));
    W::devices($task->poster, 2);
    $note = 'Tawag 0917 000 1234 po, sikretong tala tungkol sa gate';

    A::apply(A::worker(), $task, ['note' => $note])->assertCreated();

    $pushes = W::pushes($task->poster);
    expect($pushes)->toHaveCount(2);

    foreach ($pushes as $push) {
        $text = $push['message']->title.' '.$push['message']->body.' '.json_encode($push['message']->data);
        expect($push['message']->data['kind'])->toBe('new_applicant')
            ->and($text)->not->toContain('0917')
            ->not->toContain('sikretong')
            ->not->toContain('[number hidden]');

        foreach (T::SECRET_STRINGS as $secret) {
            expect($text)->not->toContain($secret);
        }
    }
});

it('pushes the Phase 5 accepted and not_selected notices to the devices of each worker', function () {
    $task = A::lockedTask(T::poster(1000));
    [[$picked, $application], [$other]] = A::pendingApplicants($task, 2);
    W::devices($picked, 1);
    W::devices($other, 2);

    A::accept($task->poster, $application)->assertOk();

    expect(W::pushKinds($picked))->toBe(['accepted'])
        ->and(W::pushKinds($other))->toBe(['not_selected', 'not_selected']);
});

it('answers the request normally when FCM refuses the push', function () {
    Exceptions::fake();
    PushFixtures::configure();
    PushFixtures::fake([PushFixtures::badPayload()]);
    $task = A::task(T::poster(0));
    W::devices($task->poster, 1);

    A::apply(A::worker(), $task)->assertCreated();

    expect(A::noticeCount($task->poster, 'new_applicant'))->toBe(1)
        ->and(PushFixtures::sends())->toHaveCount(1);
});
