<?php

use App\Enums\ApplicationStatus;
use App\Enums\TaskStatus;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Exceptions\Domain\AccountSuspended;
use App\Models\Application;
use App\Models\User;
use App\Models\Verification;
use App\Services\ApplicationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\ImageFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 8, Q10–Q13: POST /admin/users/{ulid}/warn {message ≤ 300},
| /suspend {reason}, /reinstate {reason}, /reset-tier {reason}, /notes {note}.
|   warn       an account_warning notice (push + in-app) whose body is the
|              message; no standing change; log user_warn
|   suspend    status suspended, suspended_reason shown to the user; each of
|              their open tasks cancelled as admin_removed with a full refund
|              (applicants told "cancelled"); their pending applications
|              withdrawn; assigned and later tasks untouched; one log
|   reinstate  suspended → active only
|   reset-tier 2 → 1 only; the user may submit a new ID; the old approved
|              verification stays
|   notes      an admin_logs user_note row whose reason is the note
| A refusal of the current state is INVALID_TRANSITION; a closed account is
| read-only (ACCOUNT_CLOSED). The platform system user is never listed and
| answers 404.
*/

const WARNING = 'Please keep your chat messages polite. This is a formal warning.';

beforeEach(function () {
    $this->push = R::boot();
    Storage::fake('private');
    $this->user = T::poster(1000, 2);
    $this->staff = AF::staff('admin');
});

function userUrl(User $user, string $action): string
{
    return "/admin/users/{$user->ulid}/{$action}";
}

// --- warn -----------------------------------------------------------------------------

it('warns: one account_warning notice whose body is the message, pushed, no standing change', function () {
    W::devices($this->user, 1);
    $standing = A::standing($this->user);
    $moderator = AF::staff('moderator');

    AF::assertFlashSuccess(AF::post($moderator, userUrl($this->user, 'warn'), ['message' => WARNING]));

    $notice = W::notifications($this->user)->assertOk()->json('data.0');
    expect($notice['kind'])->toBe('account_warning')
        ->and($notice['body'])->toBe(WARNING)
        ->and($notice['task_ulid'])->toBeNull()
        ->and(A::noticeCount($this->user))->toBe(1)
        ->and(W::pushKinds($this->user))->toBe(['account_warning'])
        ->and(A::standing($this->user))->toBe($standing);
    $log = AF::assertLogged($moderator, 'user_warn', $this->user);
    expect($log->reason)->toBe(WARNING);
});

it('refuses a warning over 300 characters or without a message (:dataset)', function (array $body) {
    $before = AF::state();

    AF::post($this->staff, userUrl($this->user, 'warn'), $body)->assertSessionHasErrors('message');

    expect(AF::state())->toBe($before);
})->with([[['message' => str_repeat('a', 301)]], [[]]]);

// --- suspend --------------------------------------------------------------------------

it('suspends: cancels and refunds every open task, withdraws pending applications, leaves work in progress', function () {
    $applicant = A::worker();
    $open1 = A::lockedTask($this->user, 300);
    A::application($open1, $applicant);
    $open2 = A::lockedTask($this->user, 200);
    $inProgress = W::started($this->user, A::worker());
    $elsewhere = A::lockedTask(T::poster(1000), 300);
    $myApplication = A::application($elsewhere, $this->user);
    $lockedBefore = WF::wallet($this->user)->locked;

    AF::assertFlashSuccess(AF::post($this->staff, userUrl($this->user, 'suspend'), ['reason' => 'Repeated scam listings']));

    $user = $this->user->fresh();
    expect($user->status)->toBe(UserStatus::Suspended)
        ->and($user->suspended_reason)->toBe('Repeated scam listings');

    foreach ([$open1, $open2] as $task) {
        $task = $task->fresh();
        expect($task->status)->toBe(TaskStatus::Cancelled)
            ->and($task->cancel_reason?->value)->toBe('admin_removed')
            ->and(T::ledgerGroups($task, 'refund'))->toBe(1);
        W::assertGroupsBalanced($task);
    }

    expect(WF::wallet($this->user)->locked)->toBe($lockedBefore - 500)
        ->and($inProgress->fresh()->status)->toBe(TaskStatus::InProgress)
        ->and($myApplication->fresh()->status)->toBe(ApplicationStatus::Withdrawn)
        ->and($elsewhere->fresh()->status)->toBe(TaskStatus::Open)
        ->and(A::noticeCount($applicant, 'cancelled'))->toBe(1)
        ->and(DB::table('applications')->where('task_id', $open1->id)->where('worker_id', $applicant->id)->value('status'))->not->toBe('pending');
    AF::assertLogged($this->staff, 'user_suspend', $this->user, ['status' => 'active'], ['status' => 'suspended']);
    W::assertLedgerClean();
});

it('makes the suspended user\'s API writes answer 403 ACCOUNT_SUSPENDED', function () {
    AF::post($this->staff, userUrl($this->user, 'suspend'), ['reason' => 'Repeated scam listings'])->assertRedirect();

    assertErrorShape(T::post($this->user, T::payload()), 403, 'ACCOUNT_SUSPENDED');
});

it('refuses a suspension reason longer than the 255-character column, and keeps one that fits', function () {
    $before = AF::state();

    AF::post($this->staff, userUrl($this->user, 'suspend'), ['reason' => str_repeat('a', 256)])->assertSessionHasErrors('reason');

    expect(AF::state())->toBe($before);

    AF::assertFlashSuccess(AF::post($this->staff, userUrl($this->user, 'suspend'), ['reason' => str_repeat('b', 255)]));

    expect($this->user->fresh()->suspended_reason)->toBe(str_repeat('b', 255));
});

it('refuses an apply from a worker suspended after the request read their account, leaving no pending application', function () {
    $worker = A::worker();
    $task = A::task(T::poster(0));
    $readByTheRequest = $worker->fresh();
    AF::post($this->staff, userUrl($worker, 'suspend'), ['reason' => 'Repeated scam listings'])->assertRedirect();

    expect(fn () => app(ApplicationService::class)->apply($readByTheRequest, $task, A::applyBody(), []))->toThrow(AccountSuspended::class);

    expect(Application::query()->where('worker_id', $worker->id)->count())->toBe(0)
        ->and($task->fresh()->applicant_count)->toBe(0);
});

it('needs a reason to suspend', function () {
    AF::post($this->staff, userUrl($this->user, 'suspend'), [])->assertSessionHasErrors('reason');

    expect($this->user->fresh()->status)->toBe(UserStatus::Active);
});

it('rolls back the suspension, the refunds and the log when the request fails after the log write', function () {
    A::lockedTask($this->user, 300);
    $before = AF::state();
    AF::failAfterLog();

    AF::post($this->staff, userUrl($this->user, 'suspend'), ['reason' => 'Repeated scam listings'])->assertStatus(500);

    expect(AF::state())->toBe($before);
});

// --- reinstate ------------------------------------------------------------------------

it('reinstates a suspended user', function () {
    $this->user->forceFill(['status' => UserStatus::Suspended, 'suspended_reason' => 'Scam'])->save();
    AF::confirmPassword();

    AF::assertFlashSuccess(AF::post($this->staff, userUrl($this->user, 'reinstate'), ['reason' => 'Appeal accepted']));

    expect($this->user->fresh()->status)->toBe(UserStatus::Active)
        ->and($this->user->fresh()->suspended_reason)->toBeNull();
    AF::assertLogged($this->staff, 'user_reinstate', $this->user, ['status' => 'suspended'], ['status' => 'active']);
});

it('refuses to reinstate an active user', function () {
    AF::confirmPassword();
    $before = AF::state();

    AF::assertFlashError(AF::post($this->staff, userUrl($this->user, 'reinstate'), ['reason' => 'Appeal accepted']), 'INVALID_TRANSITION');

    expect(AF::state())->toBe($before);
});

// --- reset tier ---------------------------------------------------------------------------

it('resets tier 2 to 1, keeps the approved verification, and lets the user submit a new ID', function () {
    $approved = Verification::factory()->for($this->user)->create(['status' => 'approved', 'reviewed_at' => now()->subMonth()]);

    AF::assertFlashSuccess(AF::post($this->staff, userUrl($this->user, 'reset-tier'), ['reason' => 'ID photo was of someone else']));

    expect($this->user->fresh()->tier)->toBe(Tier::ProfileComplete)
        ->and($approved->fresh()->status->value)->toBe('approved');
    AF::assertLogged($this->staff, 'user_tier_reset', $this->user, ['tier' => 2], ['tier' => 1]);

    W::multipart($this->user, '/api/v1/me/verification', [
        'id_type' => 'philsys', 'id_image' => ImageFixtures::fakeJpeg(400, 300, 'id.jpg'), 'selfie' => ImageFixtures::fakeJpeg(300, 300, 'selfie.jpg'),
        'id_consent_version' => (string) config('bayanihan.legal.id_consent_version'),
    ])->assertCreated();
});

it('marks the approved verification revoked when resetting the tier, keeping it approved for history', function () {
    $approved = Verification::factory()->for($this->user)->create(['status' => 'approved', 'reviewed_at' => now()->subMonth()]);
    $rejected = Verification::factory()->for($this->user)->create(['status' => 'rejected', 'reject_reason' => 'blurry', 'reviewed_at' => now()->subMonths(2)]);

    AF::assertFlashSuccess(AF::post($this->staff, userUrl($this->user, 'reset-tier'), ['reason' => 'ID photo was of someone else']));

    $revokedAt = DB::table('verifications')->where('id', $approved->id)->value('revoked_at');
    expect($revokedAt)->not->toBeNull()
        ->and($approved->fresh()->status->value)->toBe('approved')
        ->and(DB::table('verifications')->where('id', $rejected->id)->value('revoked_at'))->toBeNull();
});

it('counts an approval as current until a reset revokes it, whatever the audit log says', function () {
    $approved = Verification::factory()->for($this->user)->create(['status' => 'approved', 'reviewed_at' => now()->subMonth()]);
    $this->user->forceFill(['tier' => Tier::ProfileComplete])->save();
    DB::table('admin_logs')->insert([
        'admin_user_id' => $this->staff->id, 'role' => 'admin', 'action' => 'user_tier_reset', 'subject_type' => $this->user->getMorphClass(),
        'subject_id' => $this->user->id, 'reason' => 'Written by hand', 'ip' => '127.0.0.1', 'created_at' => now(),
    ]);
    $submit = fn () => W::multipart($this->user, '/api/v1/me/verification', [
        'id_type' => 'philsys', 'id_image' => ImageFixtures::fakeJpeg(400, 300, 'id.jpg'), 'selfie' => ImageFixtures::fakeJpeg(300, 300, 'selfie.jpg'),
        'id_consent_version' => (string) config('bayanihan.legal.id_consent_version'),
    ]);

    $submit()->assertStatus(409)->assertJsonPath('code', 'ALREADY_VERIFIED');

    DB::table('verifications')->where('id', $approved->id)->update(['revoked_at' => now()]);

    $submit()->assertCreated();
});

it('rolls back the tier reset and the revocation when the request fails after the log write', function () {
    $approved = Verification::factory()->for($this->user)->create(['status' => 'approved', 'reviewed_at' => now()->subMonth()]);
    $before = AF::state();
    AF::failAfterLog();

    AF::post($this->staff, userUrl($this->user, 'reset-tier'), ['reason' => 'ID photo was of someone else'])->assertStatus(500);

    expect(AF::state())->toBe($before)
        ->and(DB::table('verifications')->where('id', $approved->id)->value('revoked_at'))->toBeNull();
});

it('refuses to reset a user who is not tier 2', function () {
    $tier1 = T::poster(0, 1);
    $before = AF::state();

    AF::assertFlashError(AF::post($this->staff, userUrl($tier1, 'reset-tier'), ['reason' => 'Check']), 'INVALID_TRANSITION');

    expect(AF::state())->toBe($before);
});

// --- notes ------------------------------------------------------------------------------

it('adds an internal note as a user_note log, shown on the user page and never to the user', function () {
    $moderator = AF::staff('moderator');

    AF::assertFlashSuccess(AF::post($moderator, userUrl($this->user, 'notes'), ['note' => 'Called her; she will return the deposit.']));

    $log = AF::assertLogged($moderator, 'user_note', $this->user);
    expect($log->reason)->toBe('Called her; she will return the deposit.')
        ->and(AF::propsJson(AF::get($this->staff, "/admin/users/{$this->user->ulid}")))->toContain('Called her; she will return the deposit.')
        ->and((string) T::get($this->user, '/api/v1/me')->getContent())->not->toContain('return the deposit')
        ->and(A::noticeCount($this->user))->toBe(0);
});

it('needs the note text', function () {
    AF::post($this->staff, userUrl($this->user, 'notes'), ['note' => ''])->assertSessionHasErrors('note');

    AF::assertNotLogged();
});

// --- who and what may be acted on ---------------------------------------------------------

it('lets a moderator warn and note but not suspend, reinstate or reset tier (:dataset)', function (string $action, array $body, bool $allowed) {
    if ($action === 'reinstate') {
        $this->user->forceFill(['status' => UserStatus::Suspended])->save();
    }
    $before = AF::state();

    $response = AF::post(AF::staff('moderator'), userUrl($this->user, $action), $body);

    if ($allowed) {
        AF::assertFlashSuccess($response);
    } else {
        AF::assertForbidden($response);
        expect(AF::state())->toBe($before);
    }
})->with([
    'warn' => ['warn', ['message' => WARNING], true],
    'notes' => ['notes', ['note' => 'Asked about the late payment.'], true],
    'suspend' => ['suspend', ['reason' => 'Scam'], false],
    'reinstate' => ['reinstate', ['reason' => 'Appeal'], false],
    'reset tier' => ['reset-tier', ['reason' => 'Fake ID'], false],
]);

it('refuses every action, the note included, on the staff member\'s own account (:dataset)', function (string $action, array $body) {
    $staff = AF::staff('owner', linked: $this->user);
    if ($action === 'reinstate') {
        $this->user->forceFill(['status' => UserStatus::Suspended])->save();
        AF::confirmPassword();
    }
    $before = AF::state();

    AF::assertSelfRefused(AF::post($staff, userUrl($this->user, $action), $body));

    expect(AF::state())->toBe($before);
})->with([
    'warn' => ['warn', ['message' => WARNING]],
    'notes' => ['notes', ['note' => 'Note on myself']],
    'suspend' => ['suspend', ['reason' => 'Scam']],
    'reinstate' => ['reinstate', ['reason' => 'Appeal']],
    'reset tier' => ['reset-tier', ['reason' => 'Fake ID']],
]);

it('keeps a closed account read-only (:dataset)', function (string $action, array $body) {
    $this->user->forceFill(['status' => UserStatus::Closed])->save();
    $before = AF::state();

    AF::assertFlashError(AF::post($this->staff, userUrl($this->user, $action), $body), 'ACCOUNT_CLOSED');

    expect(AF::state())->toBe($before);
})->with([
    'warn' => ['warn', ['message' => WARNING]],
    'suspend' => ['suspend', ['reason' => 'Scam']],
    'reset tier' => ['reset-tier', ['reason' => 'Fake ID']],
]);

it('answers 404 for the platform system user (:dataset)', function (string $action, array $body) {
    $platform = WF::platform();

    AF::post($this->staff, userUrl($platform, $action), $body)->assertNotFound();

    AF::assertNotLogged();
})->with([
    'warn' => ['warn', ['message' => WARNING]],
    'suspend' => ['suspend', ['reason' => 'Scam']],
    'notes' => ['notes', ['note' => 'x']],
]);

it('writes nothing for a staff member without 2FA or an inactive one', function () {
    $before = AF::state();

    AF::assertRedirectsToSetup(AF::post(AF::staff('admin', twoFactor: false), userUrl($this->user, 'suspend'), ['reason' => 'Scam']));
    AF::assertRedirectsToLogin(AF::post(AF::staff('admin', active: false), userUrl($this->user, 'suspend'), ['reason' => 'Scam']));

    expect(AF::state())->toBe($before);
});

it('rolls back the warning, the note or the reinstatement and its log when the request fails after the log write (:dataset)', function (string $action, array $body) {
    W::devices($this->user, 1);
    if ($action === 'reinstate') {
        $this->user->forceFill(['status' => UserStatus::Suspended, 'suspended_reason' => 'Scam'])->save();
        AF::confirmPassword();
    }
    $before = AF::state();
    AF::failAfterLog();

    AF::post($this->staff, userUrl($this->user, $action), $body)->assertStatus(500);

    expect(AF::state())->toBe($before)
        ->and(W::pushKinds($this->user))->toBe([]);
})->with([
    'warn' => ['warn', ['message' => WARNING]],
    'note' => ['notes', ['note' => 'Called about the delay.']],
    'reinstate' => ['reinstate', ['reason' => 'Appeal accepted']],
]);
