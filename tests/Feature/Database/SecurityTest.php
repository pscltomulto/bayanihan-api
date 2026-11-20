<?php

use App\Enums\Tier;
use App\Models\AdminUser;
use App\Models\Setting;
use App\Models\Task;
use App\Models\TaskLocation;
use App\Models\User;
use App\Models\Wallet;
use Database\Seeders\OwnerAdminSeeder;
use Database\Seeders\PlatformUserSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use MatanYadaev\EloquentSpatial\Objects\Point;

// ---------------------------------------------------------------------------
// Mass assignment: only client/admin-editable fields are fillable
// ---------------------------------------------------------------------------

it('turns on the silently-discarded-attributes guard outside production', function () {
    expect(Model::preventsSilentlyDiscardingAttributes())->toBeTrue();
});

it('refuses to mass-assign the server-derived :model :attribute', function (string $model, string $attribute, mixed $value) {
    $class = "App\\Models\\$model";

    expect(fn () => new $class([$attribute => $value]))->toThrow(MassAssignmentException::class)
        ->and(fn () => (new $class)->fill([$attribute => $value]))->toThrow(MassAssignmentException::class);
})->with([
    ['User', 'tier', 2],
    ['User', 'status', 'suspended'],
    ['User', 'phone', '+639171234567'],
    ['User', 'phone_verified_at', '2026-01-01 00:00:00'],
    ['User', 'legal_name', 'Juan Dela Cruz'],
    ['User', 'birth_date', '1990-01-01'],
    ['User', 'suspended_reason', 'x'],
    ['User', 'photo_path', 'photos/a.jpg'],
    ['Task', 'status', 'completed'],
    ['Task', 'points', 5000],
    ['Task', 'fee', 0],
    ['Task', 'version', 9],
    ['Task', 'poster_id', 1],
    ['Task', 'worker_id', 1],
    ['Task', 'moderation', 'visible'],
    ['Task', 'report_count', 0],
    ['Task', 'completed_at', '2026-01-01 00:00:00'],
    ['Task', 'completed_by', 'poster'],
    ['Task', 'auto_release_at', '2026-01-01 00:00:00'],
    ['AdminUser', 'role', 'owner'],
    ['AdminUser', 'active', true],
    ['AdminUser', 'password', 'secret'],
    ['AdminUser', 'two_factor_secret', 'secret'],
    ['AdminUser', 'linked_user_id', 1],
    ['AdminUser', 'last_login_at', '2026-01-01 00:00:00'],
    ['CashIn', 'status', 'paid'],
    ['CashIn', 'points', 1000],
    ['CashIn', 'provider_ref', 'ref'],
    ['CashIn', 'paid_at', '2026-01-01 00:00:00'],
    ['CashOut', 'status', 'paid'],
    ['CashOut', 'net_amount', 1000],
    ['CashOut', 'provider_ref', 'ref'],
    ['CashOut', 'paid_at', '2026-01-01 00:00:00'],
    ['Application', 'status', 'accepted'],
    ['Application', 'match_score', 100],
    ['Application', 'distance_m', 0],
    ['Application', 'category_done', 99],
    ['Application', 'worker_id', 1],
    ['Dispute', 'outcome', 'full_to_worker'],
    ['Dispute', 'status', 'resolved'],
    ['Dispute', 'worker_share', 100],
    ['Dispute', 'admin_user_id', 1],
    ['Rating', 'visible', true],
    ['UserStats', 'rating_sum', 50],
    ['TaskLocation', 'landmark', 'x'],
    ['Setting', 'value', ['min' => 0]],
    ['ChatRead', 'last_read_message_id', 1],
    ['Wallet', 'available', 1000000],
    ['LedgerEntry', 'amount', 1000000],
    ['AdminLog', 'reason', 'x'],
]);

it('silently drops a guarded attribute when the guard is off, as in production', function () {
    Model::preventSilentlyDiscardingAttributes(false);

    try {
        $user = new User(['tier' => Tier::IdVerified, 'display_name' => 'Maria']);
    } finally {
        Model::preventSilentlyDiscardingAttributes(true);
    }

    expect($user->getAttributes())->not->toHaveKey('tier')
        ->and($user->display_name)->toBe('Maria');
});

it('mass-assigns the client-editable fields of users and tasks', function () {
    $user = new User(['display_name' => 'Maria', 'bio' => 'Hi', 'language' => 'en', 'barangay_id' => 1]);
    $task = new Task(['title' => 'Clean yard', 'description' => 'Rake leaves', 'category_id' => 1, 'deadline_at' => '2026-12-01 10:00:00']);
    $admin = new AdminUser(['name' => 'Ana', 'email' => 'ana@example.test']);

    expect($user->display_name)->toBe('Maria')
        ->and($task->title)->toBe('Clean yard')
        ->and($admin->email)->toBe('ana@example.test');
});

it('keeps server-derived columns writable through forceFill', function () {
    $user = (new User)->forceFill(['tier' => Tier::IdVerified]);

    expect($user->tier)->toBe(Tier::IdVerified);
});

it('runs the seeders outside db:seed, without Model::unguarded', function () {
    config(['bayanihan.owner_admin' => ['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'a-long-password']]);

    (new SettingSeeder)->run();
    (new PlatformUserSeeder)->run();
    (new OwnerAdminSeeder)->run();
    (new PlatformUserSeeder)->run();
    (new OwnerAdminSeeder)->run();

    expect(Setting::query()->count())->toBe(7)
        ->and(User::query()->count())->toBe(1)
        ->and(AdminUser::query()->where('email', 'owner@example.test')->value('role')?->value)->toBe('owner');
});

// ---------------------------------------------------------------------------
// The exact pin never serializes
// ---------------------------------------------------------------------------

it('never serializes the exact pin, landmark or address of a task with its location loaded', function () {
    // A fixed public approx point, so a random one can never contain the pin's digits.
    $task = Task::factory()->create(['approx_location' => new Point(9.300001, 123.300001, 4326)]);
    TaskLocation::factory()->create([
        'task_id' => $task->id,
        'location' => new Point(9.312345, 123.298765, 4326),
        'start_location' => new Point(9.312111, 123.298111, 4326),
        'proof_location' => new Point(9.312222, 123.298222, 4326),
        'landmark' => 'Behind the green gate',
        'address_text' => 'Purok 3, Lamion',
    ]);

    $task = Task::query()->with('location')->findOrFail($task->id);
    $json = $task->toJson();
    $locationJson = $task->location?->toJson();

    expect($task->relationLoaded('location'))->toBeTrue()
        ->and($task->toArray())->not->toHaveKey('location')
        ->and($json)->not->toContain('9.312')
        ->and($json)->not->toContain('Behind the green gate')
        ->and($json)->not->toContain('Purok 3')
        ->and($locationJson)->not->toContain('9.312')
        ->and($locationJson)->not->toContain('Behind the green gate')
        ->and($locationJson)->not->toContain('Purok 3');
});

// ---------------------------------------------------------------------------
// Platform user
// ---------------------------------------------------------------------------

it('seeds the platform wallet with cash-out frozen', function () {
    $this->seed();

    $user = User::query()->where('phone', config('bayanihan.platform_user_phone'))->firstOrFail();

    expect(Wallet::query()->findOrFail($user->id)->cash_out_frozen)->toBeTrue();
});

it('recognises the platform user and only the platform user', function () {
    $this->seed();

    $platform = User::query()->where('phone', config('bayanihan.platform_user_phone'))->firstOrFail();

    expect($platform->isPlatform())->toBeTrue()
        ->and(User::factory()->create()->isPlatform())->toBeFalse();
});

// ---------------------------------------------------------------------------
// Insert-only builder
// ---------------------------------------------------------------------------

it('refuses updateOrInsert and truncate on :model', function (string $model) {
    $class = "App\\Models\\$model";
    $record = $class::factory()->create();

    expect(fn () => $class::query()->updateOrInsert(['id' => $record->id], ['reason' => 'tampered']))->toThrow(LogicException::class)
        ->and(fn () => $class::query()->truncate())->toThrow(LogicException::class)
        ->and(fn () => $class::truncate())->toThrow(LogicException::class)
        ->and(DB::table($record->getTable())->where('id', $record->id)->value('reason'))->toBe($record->reason);
})->with(['LedgerEntry', 'AdminLog']);
