<?php

use App\Enums\TaskStatus;
use App\Enums\Tier;
use App\Models\AdminLog;
use App\Models\Barangay;
use App\Models\ChatRead;
use App\Models\LedgerEntry;
use App\Models\Task;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use MatanYadaev\EloquentSpatial\Objects\Point;

// ---------------------------------------------------------------------------
// Enum casts
// ---------------------------------------------------------------------------

it('casts task status to the TaskStatus enum', function () {
    $task = Task::factory()->create(['status' => TaskStatus::Open]);

    expect($task->fresh()->status)->toBe(TaskStatus::Open)
        ->and(DB::table('tasks')->where('id', $task->id)->value('status'))->toBe('open');
});

it('casts user tier to the int-backed Tier enum', function () {
    $user = User::factory()->create(['tier' => Tier::from(2)]);

    expect($user->fresh()->tier)->toBe(Tier::from(2))
        ->and((new ReflectionEnum(Tier::class))->getBackingType()?->getName())->toBe('int')
        ->and((int) DB::table('users')->where('id', $user->id)->value('tier'))->toBe(2);
});

it('round-trips :model :attribute through enum :enum', function (string $model, string $attribute, string $enum, string|int $value) {
    $class = "App\\Models\\$model";
    $enumClass = "App\\Enums\\$enum";

    $created = $class::factory()->create([$attribute => $enumClass::from($value)]);
    $reloaded = $class::query()->whereKey($created->getKey())->first();

    expect($reloaded->{$attribute})->toBe($enumClass::from($value))
        ->and(DB::table($created->getTable())->where($created->getKeyName(), $created->getKey())->value($attribute))->toEqual($value);
})->with([
    ['User', 'status', 'UserStatus', 'suspended'],
    ['User', 'language', 'Language', 'en'],
    ['Device', 'platform', 'DevicePlatform', 'android'],
    ['PayoutAccount', 'channel', 'PayoutChannel', 'maya'],
    ['Verification', 'id_type', 'IdType', 'philsys'],
    ['Verification', 'status', 'VerificationStatus', 'approved'],
    ['Verification', 'reject_reason', 'VerificationRejectReason', 'blurry'],
    ['LedgerEntry', 'type', 'LedgerType', 'escrow_release'],
    ['LedgerEntry', 'bucket', 'LedgerBucket', 'locked'],
    ['CashIn', 'provider', 'PaymentProvider', 'paymongo'],
    ['CashIn', 'channel', 'PayoutChannel', 'gcash'],
    ['CashIn', 'status', 'CashInStatus', 'paid'],
    ['CashOut', 'status', 'CashOutStatus', 'processing'],
    ['ModerationWord', 'language', 'ModerationLanguage', 'ceb'],
    ['ModerationWord', 'action', 'ModerationAction', 'review'],
    ['Task', 'status', 'TaskStatus', 'proof_submitted'],
    ['Task', 'cancel_reason', 'TaskCancelReason', 'no_start'],
    ['Task', 'location_source', 'LocationSource', 'manual'],
    ['Task', 'applications_closed_reason', 'ApplicationsClosedReason', 'poster_closed'],
    ['Task', 'completed_by', 'CompletedBy', 'auto_release'],
    ['Task', 'moderation', 'TaskModeration', 'held'],
    ['TaskPhoto', 'kind', 'TaskPhotoKind', 'proof'],
    ['Application', 'status', 'ApplicationStatus', 'not_selected'],
    ['ChatMessage', 'type', 'ChatMessageType', 'system'],
    ['Rating', 'role_of_rated', 'RatedRole', 'worker'],
    ['Dispute', 'reason', 'DisputeReason', 'poor_quality'],
    ['Dispute', 'status', 'DisputeStatus', 'awaiting_response'],
    ['Dispute', 'outcome', 'DisputeOutcome', 'split'],
    ['Report', 'reason', 'ReportReason', 'scam'],
    ['Report', 'status', 'ReportStatus', 'actioned'],
    ['Report', 'action_taken', 'ReportAction', 'suspended'],
    ['AdminUser', 'role', 'AdminRole', 'moderator'],
    ['AdminLog', 'action', 'AdminAction', 'dispute_resolve'],
]);

// ---------------------------------------------------------------------------
// Spatial casts
// ---------------------------------------------------------------------------

it('round-trips the barangay center as a Point with SRID 4326', function () {
    $barangay = Barangay::factory()->create(['center' => new Point(9.3068, 123.3054, 4326)]);

    $center = $barangay->fresh()->center;

    expect($center)->toBeInstanceOf(Point::class)
        ->and($center->latitude)->toEqualWithDelta(9.3068, 0.000001)
        ->and($center->longitude)->toEqualWithDelta(123.3054, 0.000001)
        ->and($center->srid)->toBe(4326);
});

it('round-trips the task approx_location as a Point with SRID 4326', function () {
    $task = Task::factory()->create(['approx_location' => new Point(9.3100, 123.3000, 4326)]);

    $location = $task->fresh()->approx_location;

    expect($location)->toBeInstanceOf(Point::class)
        ->and($location->latitude)->toEqualWithDelta(9.3100, 0.000001)
        ->and($location->longitude)->toEqualWithDelta(123.3000, 0.000001)
        ->and($location->srid)->toBe(4326);
});

// ---------------------------------------------------------------------------
// ULIDs
// ---------------------------------------------------------------------------

it('generates a 26-character ulid while keeping the integer id as primary key for :model', function (string $model) {
    $class = "App\\Models\\$model";
    $record = $class::factory()->create();

    expect($record->getKeyName())->toBe('id')
        ->and($record->getKey())->toBeInt()
        ->and($record->ulid)->toBeString()->toHaveLength(26)
        ->and(DB::table($record->getTable())->where('id', $record->id)->value('ulid'))->toBe($record->ulid);
})->with(['User', 'Task', 'Application', 'CashIn', 'CashOut', 'Dispute']);

it('routes :model by ulid instead of the numeric id', function (string $model) {
    $class = "App\\Models\\$model";

    expect((new $class)->getRouteKeyName())->toBe('ulid');
})->with(['User', 'Task', 'Application', 'CashIn', 'CashOut', 'Dispute']);

it('keeps user ulids unique per user', function () {
    $ulids = User::factory()->count(3)->create()->pluck('ulid');

    expect($ulids->unique())->toHaveCount(3);
});

// ---------------------------------------------------------------------------
// Hidden attributes
// ---------------------------------------------------------------------------

it('hides private attributes of :model from toArray', function (string $model, array $attributes, array $hidden) {
    $class = "App\\Models\\$model";
    $record = $class::factory()->create($attributes);

    expect($record->getHidden())->toContain(...$hidden)
        ->and(array_keys($record->toArray()))->not->toContain(...$hidden);
})->with([
    'User' => ['User', ['phone' => '+639171234567', 'legal_name' => 'Juan Dela Cruz', 'birth_date' => '1990-01-01', 'suspended_reason' => 'Scam reports', 'last_active_at' => '2026-01-01 08:00:00'], ['phone', 'legal_name', 'birth_date', 'suspended_reason', 'last_active_at', 'deleted_at']],
    'AdminUser' => ['AdminUser', ['two_factor_secret' => 'secret', 'two_factor_recovery_codes' => '["code"]'], ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes']],
    'OtpCode' => ['OtpCode', [], ['code_hash', 'phone', 'ip']],
    'Verification' => ['Verification', ['id_image_path' => 'ids/a.jpg', 'selfie_path' => 'ids/b.jpg'], ['id_image_path', 'selfie_path']],
    'PayoutAccount' => ['PayoutAccount', ['account_number' => '09171234567'], ['account_number']],
    'CashOut' => ['CashOut', [], ['account_number', 'account_name']],
    'Device' => ['Device', [], ['fcm_token']],
    'PaymentWebhook' => ['PaymentWebhook', [], ['payload']],
    'AdminLog' => ['AdminLog', [], ['ip']],
    'ModerationWord' => ['ModerationWord', [], ['word']],
    'TaskLocation' => ['TaskLocation', ['address_text' => 'Purok 3, Lamion'], ['location', 'start_location', 'proof_location', 'landmark', 'address_text']],
]);

it('leaves public user attributes visible in toArray', function () {
    $array = User::factory()->create(['display_name' => 'Maria'])->toArray();

    expect($array)->toHaveKeys(['ulid', 'display_name'])
        ->and($array['display_name'])->toBe('Maria');
});

// ---------------------------------------------------------------------------
// Insert-only guards
// ---------------------------------------------------------------------------

it('refuses to update a ledger entry', function () {
    $entry = LedgerEntry::factory()->create(['reason' => 'original']);

    expect(fn () => $entry->update(['reason' => 'changed']))->toThrow(LogicException::class)
        ->and(DB::table('ledger_entries')->where('id', $entry->id)->value('reason'))->toBe('original');
});

it('refuses to delete a ledger entry', function () {
    $entry = LedgerEntry::factory()->create();

    expect(fn () => $entry->delete())->toThrow(LogicException::class)
        ->and(DB::table('ledger_entries')->where('id', $entry->id)->exists())->toBeTrue();
});

it('refuses to update an admin log', function () {
    $log = AdminLog::factory()->create(['reason' => 'original']);

    expect(fn () => $log->update(['reason' => 'changed']))->toThrow(LogicException::class)
        ->and(DB::table('admin_logs')->where('id', $log->id)->value('reason'))->toBe('original');
});

it('refuses to delete an admin log', function () {
    $log = AdminLog::factory()->create();

    expect(fn () => $log->delete())->toThrow(LogicException::class)
        ->and(DB::table('admin_logs')->where('id', $log->id)->exists())->toBeTrue();
});

it('allows inserting ledger entries and admin logs', function () {
    LedgerEntry::factory()->create();
    AdminLog::factory()->create();

    expect(DB::table('ledger_entries')->count())->toBe(1)
        ->and(DB::table('admin_logs')->count())->toBe(1);
});

it('guards every attribute on Wallet and LedgerEntry', function () {
    $wallet = new Wallet;
    $entry = new LedgerEntry;

    expect($wallet->isFillable('available'))->toBeFalse()
        ->and($wallet->getGuarded())->toBe(['*'])
        ->and($entry->isFillable('amount'))->toBeFalse()
        ->and($entry->getGuarded())->toBe(['*']);
});

// ---------------------------------------------------------------------------
// Soft deletes
// ---------------------------------------------------------------------------

it('uses SoftDeletes on :model', function (string $model) {
    expect(class_uses_recursive("App\\Models\\$model"))->toContain(SoftDeletes::class);
})->with(['User', 'Task', 'PayoutAccount']);

it('keeps the row and stamps deleted_at when :model is deleted', function (string $model) {
    $class = "App\\Models\\$model";
    $record = $class::factory()->create();

    $record->delete();

    // fresh() ignores global scopes, so check through the soft-delete scope with find().
    expect($class::find($record->id))->toBeNull()
        ->and($class::withTrashed()->find($record->id)->trashed())->toBeTrue()
        ->and(DB::table($record->getTable())->where('id', $record->id)->value('deleted_at'))->not->toBeNull();
})->with(['User', 'Task', 'PayoutAccount']);

it('does not soft delete models outside users, tasks and payout accounts', function (string $model) {
    expect(class_uses_recursive("App\\Models\\$model"))->not->toContain(SoftDeletes::class);
})->with(['Wallet', 'LedgerEntry', 'Application', 'CashIn', 'CashOut', 'Dispute', 'Category', 'Barangay']);

// ---------------------------------------------------------------------------
// Default SRID and composite keys (code review, round 2)
// ---------------------------------------------------------------------------

it('saves a Point built without an SRID as SRID 4326', function () {
    $barangay = Barangay::factory()->create(['center' => new Point(9.3068, 123.3054)]);

    $srid = DB::table('barangays')->where('id', $barangay->id)->selectRaw('ST_SRID(center) AS srid')->value('srid');

    expect((int) $srid)->toBe(4326)
        ->and($barangay->fresh()->center->srid)->toBe(4326);
});

it('tells composite-key rows apart in is() by every key column', function () {
    $first = ChatRead::factory()->create();
    $second = ChatRead::factory()->create(['task_id' => $first->task_id]);
    $same = ChatRead::query()->where('task_id', $first->task_id)->where('user_id', $first->user_id)->firstOrFail();

    expect($first->getKey())->toBe($second->getKey())
        ->and($first->is($second))->toBeFalse()
        ->and($first->isNot($second))->toBeTrue()
        ->and($first->is($same))->toBeTrue();
});
