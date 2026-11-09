<?php

use App\Models\AdminUser;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\AdminFixtures as AF;

/*
| Plan task 10: Admin/Logs/Index (prop logs, newest first, each {action,
| staff (name), role, subject_type, subject_ulid, before, after, reason,
| amount, created_at}; filters ?action=, ?subject_type= with ?subject=
| (ulid), ?from= / ?to= (Y-m-d, Manila days)). Owner and admin see every
| row; a moderator sees only their own. No address ever leaves the server.
*/

function logRow(AdminUser $staff, string $action, User $subject, string $at, string $reason = 'Checked'): void
{
    DB::table('admin_logs')->insert([
        'admin_user_id' => $staff->id, 'role' => $staff->role->value, 'action' => $action,
        'subject_type' => 'user', 'subject_id' => $subject->id, 'before' => json_encode(['status' => 'active']),
        'after' => json_encode(['status' => 'suspended']), 'amount' => null, 'reason' => $reason, 'approved_by' => null,
        'ip' => '198.51.100.23', 'created_at' => Carbon::parse($at, 'UTC'),
    ]);
}

beforeEach(function () {
    $this->owner = AF::staff('owner', attributes: ['name' => 'Olive Owner']);
    $this->moderator = AF::staff('moderator', attributes: ['name' => 'Mara Moderator']);
    $this->ana = User::factory()->tier1()->create();
    $this->ben = User::factory()->tier1()->create();

    logRow($this->owner, 'user_suspend', $this->ana, '2026-11-04 03:00:00', 'Scam listings');
    logRow($this->moderator, 'user_warn', $this->ben, '2026-11-05 03:00:00', 'Rude chat');
    logRow($this->owner, 'user_note', $this->ben, '2026-11-05 15:30:00', 'Called him');
});

function logReasons(?AdminUser $staff, string $query = ''): array
{
    $response = AF::get($staff, '/admin/logs'.$query);
    AF::assertPage($response, 'Admin/Logs/Index');

    return array_column(AF::listOf(AF::props($response), 'logs'), 'reason');
}

it('shows owner and admin every row, newest first (:dataset)', function (string $role) {
    $staff = $role === 'owner' ? $this->owner : AF::staff('admin');

    expect(logReasons($staff))->toBe(['Called him', 'Rude chat', 'Scam listings']);
})->with(['owner', 'admin']);

it('shows a moderator only their own rows, whatever the filter', function () {
    expect(logReasons($this->moderator))->toBe(['Rude chat'])
        ->and(logReasons($this->moderator, '?action=user_suspend'))->toBe([])
        ->and(logReasons($this->moderator, "?subject_type=user&subject={$this->ana->ulid}"))->toBe([]);
});

it('filters by staff member for owner and admin, and ignores the staff filter for a moderator', function () {
    expect(logReasons($this->owner, "?staff={$this->moderator->id}"))->toBe(['Rude chat'])
        ->and(logReasons(AF::staff('admin'), "?staff={$this->owner->id}"))->toBe(['Called him', 'Scam listings'])
        ->and(logReasons($this->moderator, "?staff={$this->owner->id}"))->toBe(['Rude chat']);
});

it('filters by action', function () {
    expect(logReasons($this->owner, '?action=user_note'))->toBe(['Called him']);
});

it('filters by subject', function () {
    expect(logReasons($this->owner, "?subject_type=user&subject={$this->ben->ulid}"))->toBe(['Called him', 'Rude chat']);
});

it('filters by Manila date: 15:30 UTC on Nov 5 is Nov 5 in Manila, 03:00 UTC on Nov 4 is Nov 4', function () {
    expect(logReasons($this->owner, '?from=2026-11-05&to=2026-11-05'))->toBe(['Called him', 'Rude chat'])
        ->and(logReasons($this->owner, '?from=2026-11-04&to=2026-11-04'))->toBe(['Scam listings']);
});

it('shows who, the role at the time, the subject ulid and the before and after', function () {
    $row = AF::listOf(AF::props(AF::get($this->owner, '/admin/logs?action=user_suspend')), 'logs')[0];

    expect($row['staff'])->toBe('Olive Owner')
        ->and($row['role'])->toBe('owner')
        ->and($row['action'])->toBe('user_suspend')
        ->and($row['subject_type'])->toBe('user')
        ->and($row['subject_ulid'])->toBe($this->ana->ulid)
        ->and($row['before'])->toBe(['status' => 'active'])
        ->and($row['after'])->toBe(['status' => 'suspended']);
});

it('never sends an address or another staff member\'s email', function () {
    $response = AF::get($this->owner, '/admin/logs');

    AF::assertNoKeys($response, ['ip', 'email', 'password']);
    expect(AF::propsJson($response))->not->toContain('198.51.100.23')->not->toContain($this->moderator->email);
});

it('has no write route', function () {
    $writes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($r) => str_starts_with($r->uri(), 'admin/logs'))
        ->flatMap(fn ($r) => $r->methods())
        ->reject(fn ($m) => in_array($m, ['GET', 'HEAD'], true));

    expect($writes->all())->toBe([]);
});
