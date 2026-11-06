<?php

use App\Enums\AdminAbility;
use App\Exceptions\Domain\AdminSelfAction;
use App\Models\Dispute;
use App\Models\Report;
use App\Models\Task;
use App\Models\User;
use App\Models\Verification;
use App\Services\Admin\AdminGate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;

/*
| Plan task 3, Q6: AdminGate::authorize (active, 2FA confirmed, role holds the
| ability) and AdminGate::assertNotSelf, the wider self-action rule for every
| role including the owner: not the linked account, not a task it posted or
| currently works, not that task's dispute, not a report naming it or a task
| of it, not its ID verification.
*/

beforeEach(function () {
    T::boot();
    $this->me = T::poster(0);
    $this->other = T::poster(0);
    $this->third = T::poster(0);
    $this->staff = AF::staff('owner', linked: $this->me);
});

function gate(): AdminGate
{
    return app(AdminGate::class);
}

/**
 * @return array<string, Closure(User $me, User $other, User $third): Model>
 */
function ownSubjects(): array
{
    return [
        'the linked account' => fn (User $me) => $me,
        'a task the linked account posted' => fn (User $me, User $other) => T::assignedTask($me, $other),
        'a task the linked account works' => fn (User $me, User $other) => T::assignedTask($other, $me),
        'the dispute on a task the linked account works' => fn (User $me, User $other) => R::disputeRow(T::assignedTask($other, $me)),
        'the dispute on a task the linked account posted' => fn (User $me, User $other) => R::disputeRow(T::assignedTask($me, $other)),
        'a report naming the linked account' => fn (User $me, User $other) => Report::query()->findOrFail(R::reportRow($other, 'user', $me->id, $me->id)),
        'a report on a task the linked account works' => function (User $me, User $other, User $third) {
            $task = T::assignedTask($other, $me);

            return Report::query()->findOrFail(R::reportRow($third, 'task', $task->id, $other->id));
        },
        'the ID verification of the linked account' => fn (User $me) => Verification::factory()->for($me)->create(),
    ];
}

it('refuses every action on the staff member\'s own things (:dataset)', function (string $case) {
    $subject = ownSubjects()[$case]($this->me, $this->other, $this->third);

    expect(fn () => gate()->assertNotSelf($this->staff, $subject))->toThrow(AdminSelfAction::class);
})->with(array_keys(ownSubjects()));

it('lets a staff member without a linked account act on the same things (:dataset)', function (string $case) {
    $unlinked = AF::staff('owner');
    $subject = ownSubjects()[$case]($this->me, $this->other, $this->third);

    gate()->assertNotSelf($unlinked, $subject);
})->with(array_keys(ownSubjects()))->throwsNoExceptions();

it('lets a linked staff member act on other people\'s things', function () {
    $task = T::assignedTask($this->other, $this->third);

    foreach ([$this->other, $task, R::disputeRow($task), Verification::factory()->for($this->other)->create()] as $subject) {
        gate()->assertNotSelf($this->staff, $subject);
    }
})->throwsNoExceptions();

it('authorizes an active staff member with confirmed 2FA whose role holds the ability', function () {
    gate()->authorize(AF::staff('moderator'), AdminAbility::from('reports.moderate'));
})->throwsNoExceptions();

it('refuses a role without the ability', function () {
    gate()->authorize(AF::staff('moderator'), AdminAbility::from('disputes.resolve'));
})->throws(AuthorizationException::class);

it('refuses an inactive staff member', function () {
    gate()->authorize(AF::staff('owner', active: false), AdminAbility::from('dashboard'));
})->throws(AuthorizationException::class);

it('refuses a staff member without confirmed 2FA', function () {
    gate()->authorize(AF::staff('owner', twoFactor: false), AdminAbility::from('dashboard'));
})->throws(AuthorizationException::class);

it('defines an admin.<ability> gate for each ability that follows the matrix (:dataset)', function (string $role) {
    $staff = AF::staff($role);

    foreach (AF::ROLE_MATRIX as $ability => $roles) {
        expect(Gate::forUser($staff)->allows("admin.{$ability}"))->toBe($roles[$role], "{$role} admin.{$ability}");
    }
})->with(AF::ROLES);

it('keeps Task and Dispute subjects typed: a deleted task still counts as the staff member\'s own', function () {
    $task = T::assignedTask($this->me, $this->other);
    $task->delete();

    expect(fn () => gate()->assertNotSelf($this->staff, Task::withTrashed()->findOrFail($task->id)))->toThrow(AdminSelfAction::class);
});
