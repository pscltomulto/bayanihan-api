<?php

use App\Enums\AdminAction;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Enums\VerificationRejectReason;
use App\Enums\VerificationStatus;
use App\Models\AdminLog;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\Verification;
use App\Services\VerificationService;
use Illuminate\Support\Carbon;

beforeEach(function () {
    $this->service = app(VerificationService::class);
    $this->admin = AdminUser::factory()->create();
    $this->user = User::factory()->tier1()->create();
    $this->verification = Verification::factory()->for($this->user)->create();
});

it('counts the 18th birthday in Manila time', function () {
    $this->travelTo(Carbon::parse('2026-10-25T17:00:00Z')); // 2026-10-26 01:00 in Manila

    $this->service->approve($this->verification, $this->admin, 'Juan Dela Cruz', '2008-10-26');

    expect($this->verification->fresh()->status)->toBe(VerificationStatus::Approved)
        ->and($this->user->fresh()->tier)->toBe(Tier::IdVerified);
});

it('is still underage the evening before the 18th birthday in Manila', function () {
    $this->travelTo(Carbon::parse('2026-10-25T15:59:00Z')); // 2026-10-25 23:59 in Manila

    $result = $this->service->approve($this->verification, $this->admin, 'Juan Dela Cruz', '2008-10-26');

    expect($result->status)->toBe(VerificationStatus::Rejected)
        ->and($result->reject_reason)->toBe(VerificationRejectReason::Underage);
});

it('refuses a malformed birth date and changes nothing', function (string $birthDate) {
    expect(fn () => $this->service->approve($this->verification, $this->admin, 'Juan Dela Cruz', $birthDate))
        ->toThrow(InvalidArgumentException::class);

    expect($this->verification->fresh()->status)->toBe(VerificationStatus::Pending)
        ->and($this->user->fresh()->birth_date)->toBeNull()
        ->and(AdminLog::query()->count())->toBe(0);
})->with(['1995-02-30', '1995-13-01', '06/01/1995', '1995-6-1', 'yesterday', '']);

it('rejects with reason other instead of approving a closed or deleted account', function (string $state) {
    $state === 'closed'
        ? $this->user->forceFill(['status' => UserStatus::Closed])->save()
        : $this->user->delete();

    $result = $this->service->approve($this->verification, $this->admin, 'Juan Dela Cruz', '1990-01-01');

    expect($result->status)->toBe(VerificationStatus::Rejected)
        ->and($result->reject_reason)->toBe(VerificationRejectReason::Other);

    $user = User::withTrashed()->findOrFail($this->user->id);
    expect($user->tier)->toBe(Tier::ProfileComplete)
        ->and($user->legal_name)->toBeNull()
        ->and($user->birth_date)->toBeNull();

    $log = AdminLog::query()->sole();
    expect($log->action)->toBe(AdminAction::VerifyReject)
        ->and($log->reason)->toBe('ID rejected: other (account closed)');
})->with(['closed', 'soft-deleted']);
