<?php

use App\Enums\TaskStatus;
use App\Models\Verification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 10: every 8a console page, as every role. No page carries a
| password, a 2FA secret, a remember token or an address. A moderator's
| pages carry no money keys. The legal name and birth date appear only on
| the user page (the ID review is checked in VerificationQueueTest); the
| phone only there, on the users list and on the ID review; the exact pin
| only on the task page; report details only on the report page.
*/

const SWEEP_DETAILS = 'Nagbebenta siya ng pekeng gamot sa grupo.';

const SWEEP_PHONE = '+639175550101';

const SWEEP_LEGAL = 'Ana Lourdes Villanueva';

const SWEEP_BIRTH = '1990-07-21';

beforeEach(function () {
    R::boot();
    Storage::fake('private');
    [$this->poster, $this->worker] = R::pair();
    $this->poster->forceFill(['phone' => SWEEP_PHONE, 'legal_name' => SWEEP_LEGAL, 'birth_date' => SWEEP_BIRTH, 'tier' => 2])->save();
    Verification::factory()->for($this->poster)->create(['status' => 'approved', 'reviewed_at' => now()]);

    $this->task = A::lockedTask($this->poster, 300, ['status' => TaskStatus::ProofSubmitted, 'worker_id' => $this->worker->id, 'applications_open' => false, 'standing_band' => 2]);
    W::chat($this->task, $this->worker, 'Andito na po ako.');
    $this->dispute = R::disputeRow($this->task, ['status' => 'open', 'statement_worker' => 'Tapos na po.']);
    $report = R::reportRow(T::poster(0, 2), 'user', $this->poster->id, $this->poster->id);
    DB::table('reports')->where('id', $report)->update(['details' => SWEEP_DETAILS]);

    $other = AF::staff('admin');
    DB::table('admin_logs')->insert([
        'admin_user_id' => $other->id, 'role' => 'admin', 'action' => 'user_note', 'subject_type' => 'user', 'subject_id' => $this->worker->id,
        'before' => null, 'after' => null, 'amount' => null, 'reason' => 'Old note', 'approved_by' => null, 'ip' => '198.51.100.77', 'created_at' => now(),
    ]);
});

/**
 * @return array<string, Closure(object): string>
 */
function sweepPages(): array
{
    return [
        'dashboard' => fn () => '/admin',
        'ID queue' => fn () => '/admin/verifications',
        'ID review' => fn ($t) => "/admin/verifications/{$t->poster->ulid}",
        'dispute queue' => fn () => '/admin/disputes',
        'dispute page' => fn ($t) => "/admin/disputes/{$t->dispute->ulid}",
        'report queue' => fn () => '/admin/reports?tab=user',
        'report page' => fn ($t) => "/admin/reports/user/{$t->poster->ulid}",
        'users list' => fn () => '/admin/users',
        'user page' => fn ($t) => "/admin/users/{$t->poster->ulid}",
        'task page' => fn ($t) => "/admin/tasks/{$t->task->ulid}",
        'task chat' => fn ($t) => "/admin/tasks/{$t->task->ulid}/chat",
        'audit log' => fn () => '/admin/logs',
    ];
}

dataset('page × role', function () {
    foreach (array_keys(sweepPages()) as $page) {
        foreach (AF::ROLES as $role) {
            yield "{$role}: {$page}" => [$page, $role];
        }
    }
});

it('keeps secrets, addresses and other staff emails off every page (:dataset)', function (string $page, string $role) {
    $staff = AF::staff($role);

    $response = AF::get($staff, sweepPages()[$page]($this));

    $response->assertOk();
    AF::assertNoKeys($response, AF::SECRET_KEYS);
    expect(AF::propsJson($response))->not->toContain('198.51.100.77')
        ->not->toContain(AF::secret($staff));
})->with('page × role');

it('sends a moderator no money on any page (:dataset)', function (string $page) {
    AF::assertNoKeys(AF::get(AF::staff('moderator'), sweepPages()[$page]($this)), AF::MONEY_KEYS);
})->with(array_keys(sweepPages()));

it('shows the legal name and birth date on the user page only (:dataset)', function (string $page) {
    $json = AF::propsJson(AF::get(AF::staff('admin'), sweepPages()[$page]($this)));

    foreach ([SWEEP_LEGAL, SWEEP_BIRTH] as $private) {
        $page === 'user page'
            ? expect($json)->toContain($private)
            : expect($json)->not->toContain($private);
    }
})->with(array_values(array_diff(array_keys(sweepPages()), ['ID review'])));

it('shows the phone only on the users list, the user page and the ID review (:dataset)', function (string $page) {
    expect(AF::propsJson(AF::get(AF::staff('admin'), sweepPages()[$page]($this))))->not->toContain(SWEEP_PHONE);
})->with(array_values(array_diff(array_keys(sweepPages()), ['users list', 'user page', 'ID review'])));

it('shows the exact pin and landmark on the task page and nowhere else (:dataset)', function (string $page) {
    $json = AF::propsJson(AF::get(AF::staff('owner'), sweepPages()[$page]($this)));

    foreach (['9.30712', '123.30891', T::LANDMARK] as $pin) {
        $page === 'task page'
            ? expect($json)->toContain($pin)
            : expect($json)->not->toContain($pin);
    }
})->with(array_keys(sweepPages()));

it('never shows a moderator the exact pin or landmark (:dataset)', function (string $page) {
    $json = AF::propsJson(AF::get(AF::staff('moderator'), sweepPages()[$page]($this)));

    foreach (['9.30712', '123.30891', T::LANDMARK] as $pin) {
        expect($json)->not->toContain($pin);
    }
})->with(array_keys(sweepPages()));

it('shows report details only on the report page (:dataset)', function (string $page) {
    $json = AF::propsJson(AF::get(AF::staff('admin'), sweepPages()[$page]($this)));

    expect(str_contains($json, SWEEP_DETAILS))->toBe($page === 'report page');
})->with(array_keys(sweepPages()));
