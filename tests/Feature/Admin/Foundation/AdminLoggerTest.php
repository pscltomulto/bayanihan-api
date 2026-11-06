<?php

use App\Enums\AdminAction;
use App\Enums\AdminRole;
use App\Models\AdminLog;
use App\Models\User;
use App\Services\Admin\AdminLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\AdminFixtures as AF;

/*
| Plan task 3: AdminLogger::write is the one writer of admin_logs. It writes
| one row inside the caller's transaction with the role the staff member has
| at that moment and the request's address. The "outside a transaction"
| refusal is in tests/Concurrency/AdminConcurrencyTest.php, where no test
| transaction wraps the call.
*/

it('writes one row with exactly the given fields inside a transaction', function () {
    $staff = AF::staff('admin');
    $approver = AF::staff('owner');
    $user = User::factory()->tier1()->create();

    $log = DB::transaction(fn () => app(AdminLogger::class)->write(
        $staff, AdminAction::Adjustment, $user, 'Goodwill credit for the outage', ['available' => 100], ['available' => 1600], 1500, $approver,
    ));

    $row = AdminLog::query()->sole();
    expect($log)->toBeInstanceOf(AdminLog::class)
        ->and($row->id)->toBe($log->id)
        ->and($row->admin_user_id)->toBe($staff->id)
        ->and($row->role)->toBe(AdminRole::Admin)
        ->and($row->action)->toBe(AdminAction::Adjustment)
        ->and($row->subject_type)->toBe('user')
        ->and($row->subject_id)->toBe($user->id)
        ->and($row->before)->toBe(['available' => 100])
        ->and($row->after)->toBe(['available' => 1600])
        ->and($row->amount)->toBe(1500)
        ->and($row->reason)->toBe('Goodwill credit for the outage')
        ->and($row->approved_by)->toBe($approver->id)
        ->and($row->created_at)->not->toBeNull();
});

it('stores the role at the time, not the role the staff member has later', function () {
    $staff = AF::staff('moderator');
    $user = User::factory()->tier1()->create();

    DB::transaction(fn () => app(AdminLogger::class)->write($staff, AdminAction::UserNote, $user, 'Asked about the late payment'));
    $staff->forceFill(['role' => AdminRole::Admin])->save();

    expect(AdminLog::query()->sole()->role)->toBe(AdminRole::Moderator);
});

it('records the address of the request that made the change', function () {
    $staff = AF::staff('admin');
    $user = User::factory()->tier1()->create();
    Route::middleware('web')->post('admin/_test/logger', fn () => DB::transaction(fn () => app(AdminLogger::class)->write($staff, AdminAction::UserWarn, $user, 'Rude messages'))->id);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->post('/admin/_test/logger')->assertOk();

    expect(DB::table('admin_logs')->value('ip'))->toBe('203.0.113.7');
});

it('keeps the address out of the model array', function () {
    $staff = AF::staff('admin');
    $user = User::factory()->tier1()->create();

    $log = DB::transaction(fn () => app(AdminLogger::class)->write($staff, AdminAction::UserWarn, $user, 'Rude messages'));

    expect($log->toArray())->not->toHaveKey('ip');
});

it('leaves no row when the surrounding transaction rolls back', function () {
    $staff = AF::staff('admin');
    $user = User::factory()->tier1()->create();

    try {
        DB::transaction(function () use ($staff, $user) {
            app(AdminLogger::class)->write($staff, AdminAction::UserWarn, $user, 'Rude messages');

            throw new RuntimeException('the action failed after logging');
        });
    } catch (RuntimeException) {
    }

    expect(AdminLog::query()->count())->toBe(0);
});
