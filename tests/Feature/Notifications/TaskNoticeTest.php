<?php

use App\Enums\NotificationKind;
use App\Models\User;
use App\Notifications\TaskNotice;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;

function noticeFor(NotificationKind $kind = NotificationKind::NewApplicant): TaskNotice
{
    return new TaskNotice($kind, 'New applicant', 'Ben S. applied to "Hugas ng kotse sa Rizal Boulevard"', '01JBF6Q2M8R4T6V8X0Z2B4D6F8');
}

it('writes one database row of the notification kind with exactly kind, title, body and task_ulid', function () {
    $user = User::factory()->create();

    $user->notify(noticeFor());

    $row = DB::table('notifications')->sole();
    $data = json_decode($row->data, true);
    ksort($data);
    expect($row->type)->toBe('new_applicant')
        ->and($row->notifiable_type)->toBe('user')
        ->and((int) $row->notifiable_id)->toBe($user->id)
        ->and(array_keys($data))->toEqualCanonicalizing(['kind', 'title', 'body', 'task_ulid'])
        ->and($data)->toBe([
            'body' => 'Ben S. applied to "Hugas ng kotse sa Rizal Boulevard"',
            'kind' => 'new_applicant',
            'task_ulid' => '01JBF6Q2M8R4T6V8X0Z2B4D6F8',
            'title' => 'New applicant',
        ]);
});

it('uses the kind as the row type for every kind (:dataset)', function (NotificationKind $kind) {
    $user = User::factory()->create();

    $user->notify(noticeFor($kind));

    expect(DB::table('notifications')->value('type'))->toBe($kind->value)
        ->and(json_decode((string) DB::table('notifications')->value('data'), true)['kind'])->toBe($kind->value);
})->with([
    NotificationKind::NewApplicant, NotificationKind::ApplicationsFull, NotificationKind::ApplicantWithdrew,
    NotificationKind::QuestionReceived, NotificationKind::Accepted, NotificationKind::NotSelected,
    NotificationKind::TaskReopened, NotificationKind::Cancelled,
]);

it('is queued after commit', function () {
    $notice = noticeFor();

    expect($notice)->toBeInstanceOf(ShouldQueue::class)
        ->and($notice->afterCommit)->toBeTrue();
});

it('writes the row once the surrounding transaction commits', function () {
    $user = User::factory()->create();

    DB::transaction(function () use ($user) {
        $user->notify(noticeFor());
        expect(DB::table('notifications')->count())->toBe(0);
    });

    expect(DB::table('notifications')->count())->toBe(1);
});

it('writes no row when the surrounding transaction rolls back', function () {
    $user = User::factory()->create();

    try {
        DB::transaction(function () use ($user) {
            $user->notify(noticeFor());

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(DB::table('notifications')->count())->toBe(0);
});
