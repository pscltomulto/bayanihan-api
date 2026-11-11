<?php

use App\Enums\AdminRole;
use App\Services\Admin\StaffService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;

/*
| Fix round 1 (8b) F3: every StaffService write re-reads the acting owner
| under its row lock, so an owner deactivated or demoted after their
| request was authorised (a stale model in hand) writes nothing.
*/

beforeEach(function () {
    R::boot();
    $this->owner = AF::staff('owner');
    AF::staff('owner');
    $this->member = AF::staff('admin', linked: T::viewer());
    $this->inactive = AF::staff('moderator', active: false);
    $this->appUser = T::viewer();
});

it('refuses a write by an owner who lost the role or was deactivated after loading (:dataset)', function (array $change, string $write) {
    $stale = $this->owner->fresh();
    DB::table('admin_users')->where('id', $this->owner->id)->update($change);
    $before = AF::stateWith('admin_users');
    $service = app(StaffService::class);

    expect(fn () => match ($write) {
        'reactivate' => $service->reactivate($stale, $this->inactive, 'Back on the team'),
        'link' => $service->link($stale, $this->inactive, $this->appUser, 'Their app account'),
        'unlink' => $service->link($stale, $this->member, null, 'Left the app'),
        'reset 2FA' => $service->resetTwoFactor($stale, $this->member, 'Lost phone'),
        'reset password' => $service->resetPassword($stale, $this->member, 'Forgot it'),
        'change role' => $service->changeRole($stale, $this->member, AdminRole::Moderator, 'Fewer duties'),
        'deactivate' => $service->deactivate($stale, $this->member, 'Left'),
    })->toThrow(AuthorizationException::class)
        ->and(AF::stateWith('admin_users'))->toBe($before);
})->with([
    'deactivated' => [['active' => false]],
    'demoted' => [['role' => 'admin']],
])->with(['reactivate', 'link', 'unlink', 'reset 2FA', 'reset password', 'change role', 'deactivate']);
