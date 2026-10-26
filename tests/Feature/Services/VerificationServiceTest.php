<?php

use App\Enums\AdminAction;
use App\Enums\Tier;
use App\Enums\VerificationRejectReason;
use App\Enums\VerificationStatus;
use App\Exceptions\Domain\VerificationNotPending;
use App\Models\AdminLog;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\Verification;
use App\Services\VerificationService;

beforeEach(function () {
    $this->service = app(VerificationService::class);
    $this->admin = AdminUser::factory()->create();
    $this->user = User::factory()->tier1()->create();
    $this->verification = Verification::factory()->for($this->user)->create();
});

it('approves a pending verification: legal name, birth date and tier 2', function () {
    $this->freezeSecond();

    $result = $this->service->approve($this->verification, $this->admin, 'Maria Clara Santos', '1995-06-01');

    $this->user->refresh();
    expect($this->user->legal_name)->toBe('Maria Clara Santos')
        ->and($this->user->birth_date->format('Y-m-d'))->toBe('1995-06-01')
        ->and($this->user->tier)->toBe(Tier::IdVerified)
        ->and($result)->toBeInstanceOf(Verification::class)
        ->and($result->status)->toBe(VerificationStatus::Approved);

    $this->verification->refresh();
    expect($this->verification->status)->toBe(VerificationStatus::Approved)
        ->and($this->verification->reject_reason)->toBeNull()
        ->and($this->verification->reviewed_by)->toBe($this->admin->id)
        ->and($this->verification->reviewed_at->equalTo(now()))->toBeTrue();
});

it('approves a user who turns 18 on the review date', function () {
    $this->freezeSecond();
    $birthDate = now(config('app.display_timezone'))->subYears(18)->format('Y-m-d');

    $this->service->approve($this->verification, $this->admin, 'Juan Dela Cruz', $birthDate);

    expect($this->verification->fresh()->status)->toBe(VerificationStatus::Approved)
        ->and($this->user->fresh()->tier)->toBe(Tier::IdVerified);
});

it('rejects as underage instead of approving when the user is under 18', function () {
    $this->freezeSecond();
    $birthDate = now(config('app.display_timezone'))->subYears(18)->addDay()->format('Y-m-d');

    $result = $this->service->approve($this->verification, $this->admin, 'Juan Dela Cruz', $birthDate);

    expect($result->status)->toBe(VerificationStatus::Rejected)
        ->and($result->reject_reason)->toBe(VerificationRejectReason::Underage);

    $this->verification->refresh();
    expect($this->verification->status)->toBe(VerificationStatus::Rejected)
        ->and($this->verification->reject_reason)->toBe(VerificationRejectReason::Underage)
        ->and($this->verification->reviewed_by)->toBe($this->admin->id)
        ->and($this->verification->reviewed_at)->not->toBeNull();

    $this->user->refresh();
    expect($this->user->tier)->toBe(Tier::ProfileComplete)
        ->and($this->user->legal_name)->toBeNull()
        ->and($this->user->birth_date)->toBeNull();
});

it('rejects a pending verification with the reason', function () {
    $this->freezeSecond();

    $result = $this->service->reject($this->verification, $this->admin, VerificationRejectReason::Blurry);

    expect($result->status)->toBe(VerificationStatus::Rejected);

    $this->verification->refresh();
    expect($this->verification->status)->toBe(VerificationStatus::Rejected)
        ->and($this->verification->reject_reason)->toBe(VerificationRejectReason::Blurry)
        ->and($this->verification->reviewed_by)->toBe($this->admin->id)
        ->and($this->verification->reviewed_at->equalTo(now()))->toBeTrue()
        ->and($this->user->fresh()->tier)->toBe(Tier::ProfileComplete);
});

it('refuses to approve a verification that is not pending', function (VerificationStatus $status) {
    $this->verification->forceFill(['status' => $status, 'reviewed_at' => now()])->save();

    $this->service->approve($this->verification, $this->admin, 'Maria Clara Santos', '1995-06-01');
})->with([VerificationStatus::Approved, VerificationStatus::Rejected])
    ->throws(VerificationNotPending::class);

it('refuses to reject a verification that is not pending', function (VerificationStatus $status) {
    $this->verification->forceFill(['status' => $status, 'reviewed_at' => now()])->save();

    $this->service->reject($this->verification, $this->admin, VerificationRejectReason::Other);
})->with([VerificationStatus::Approved, VerificationStatus::Rejected])
    ->throws(VerificationNotPending::class);

it('checks the stored status, not a stale model copy', function () {
    $stale = Verification::query()->findOrFail($this->verification->id);
    $this->service->reject($this->verification, $this->admin, VerificationRejectReason::Blurry);

    expect(fn () => $this->service->approve($stale, $this->admin, 'Maria Clara Santos', '1995-06-01'))
        ->toThrow(VerificationNotPending::class);
    expect($this->user->fresh()->tier)->toBe(Tier::ProfileComplete);
});

it('leaves the user untouched when approval is refused', function () {
    $this->verification->forceFill(['status' => VerificationStatus::Rejected])->save();

    try {
        $this->service->approve($this->verification, $this->admin, 'Maria Clara Santos', '1995-06-01');
    } catch (VerificationNotPending) {
    }

    $this->user->refresh();
    expect($this->user->tier)->toBe(Tier::ProfileComplete)
        ->and($this->user->legal_name)->toBeNull();
});

it('writes an admin log for an approval', function () {
    $this->service->approve($this->verification, $this->admin, 'Maria Clara Santos', '1995-06-01');

    $log = AdminLog::query()->sole();
    expect($log->admin_user_id)->toBe($this->admin->id)
        ->and($log->action)->toBe(AdminAction::VerifyApprove)
        ->and($log->subject_type)->toBe('verification')
        ->and($log->subject_id)->toBe($this->verification->id);
});

it('writes an admin log for a rejection', function () {
    $this->service->reject($this->verification, $this->admin, VerificationRejectReason::Blurry);

    $log = AdminLog::query()->sole();
    expect($log->action)->toBe(AdminAction::VerifyReject)
        ->and($log->subject_id)->toBe($this->verification->id);
});

it('writes a rejection admin log for an underage auto-reject', function () {
    $this->service->approve($this->verification, $this->admin, 'Juan Dela Cruz', now()->subYears(17)->format('Y-m-d'));

    expect(AdminLog::query()->sole()->action)->toBe(AdminAction::VerifyReject);
});

it('exposes VerificationNotPending as 409 VERIFICATION_NOT_PENDING', function () {
    $e = new VerificationNotPending;

    expect($e->status())->toBe(409)
        ->and($e->errorCode())->toBe('VERIFICATION_NOT_PENDING');
});
