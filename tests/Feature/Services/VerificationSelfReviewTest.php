<?php

use App\Enums\AdminAction;
use App\Enums\Tier;
use App\Enums\VerificationRejectReason;
use App\Enums\VerificationStatus;
use App\Exceptions\Domain\AdminSelfAction;
use App\Models\AdminLog;
use App\Models\User;
use App\Models\Verification;
use App\Services\VerificationService;
use Illuminate\Auth\Access\AuthorizationException;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures;

/*
| Plan task 3, D14: VerificationService (Phase 3) now checks, inside its
| transaction, that the reviewer may review IDs and is not reviewing their
| own linked account, and logs through AdminLogger. The Phase 3 tests in
| VerificationServiceTest and VerificationReviewRulesTest stay unchanged.
*/

beforeEach(function () {
    $this->user = User::factory()->tier1()->create();
    $this->verification = Verification::factory()->for($this->user)->create();
});

it('refuses to approve the reviewer\'s own linked account and writes nothing', function () {
    $staff = AF::staff('owner', linked: $this->user);

    expect(fn () => app(VerificationService::class)->approve($this->verification, $staff, 'Maria Clara Santos', '1995-06-01'))
        ->toThrow(AdminSelfAction::class);

    expect($this->verification->fresh()->status)->toBe(VerificationStatus::Pending)
        ->and($this->user->fresh()->tier)->toBe(Tier::ProfileComplete)
        ->and($this->user->fresh()->legal_name)->toBeNull()
        ->and(AdminLog::query()->count())->toBe(0);
});

it('refuses to reject the reviewer\'s own linked account and writes nothing', function () {
    $staff = AF::staff('moderator', linked: $this->user);

    expect(fn () => app(VerificationService::class)->reject($this->verification, $staff, VerificationRejectReason::Blurry))
        ->toThrow(AdminSelfAction::class);

    expect($this->verification->fresh()->status)->toBe(VerificationStatus::Pending)
        ->and(AdminLog::query()->count())->toBe(0);
});

it('lets another staff member review the same account', function () {
    AF::staff('owner', linked: $this->user);
    $reviewer = AF::staff('moderator');

    app(VerificationService::class)->approve($this->verification, $reviewer, 'Maria Clara Santos', '1995-06-01');

    expect($this->verification->fresh()->status)->toBe(VerificationStatus::Approved);
    AF::assertLogged($reviewer, AdminAction::VerifyApprove->value, $this->verification, ['status' => 'pending', 'tier' => 1], ['status' => 'approved', 'tier' => 2]);
});

it('refuses an inactive reviewer inside the service', function () {
    $staff = AF::staff('admin', active: false);

    expect(fn () => app(VerificationService::class)->approve($this->verification, $staff, 'Maria Clara Santos', '1995-06-01'))
        ->toThrow(AuthorizationException::class);

    expect($this->verification->fresh()->status)->toBe(VerificationStatus::Pending);
});

it('sends the user one verification_result notice on approval and on rejection', function () {
    $other = Verification::factory()->for(User::factory()->tier1())->create();
    $reviewer = AF::staff('admin');

    app(VerificationService::class)->approve($this->verification, $reviewer, 'Maria Clara Santos', '1995-06-01');
    app(VerificationService::class)->reject($other, $reviewer, VerificationRejectReason::Blurry);

    expect(ApplicationFixtures::noticeCount($this->user, 'verification_result'))->toBe(1)
        ->and(ApplicationFixtures::noticeCount($other->user_id, 'verification_result'))->toBe(1);
});
