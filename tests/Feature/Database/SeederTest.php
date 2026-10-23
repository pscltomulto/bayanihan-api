<?php

use App\Models\Barangay;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use MatanYadaev\EloquentSpatial\Objects\Point;

const SEED_BARANGAYS = [
    'Bagacay', 'Bajumpandan', 'Balugo', 'Banilad', 'Bantayan', 'Batinguel', 'Bunao', 'Cadawinonan',
    'Calindagan', 'Camanjac', 'Candau-ay', 'Cantil-e', 'Daro', 'Junob', 'Looc', 'Mangnao-Canal', 'Motong',
    'Piapi', 'Poblacion 1', 'Poblacion 2', 'Poblacion 3', 'Poblacion 4', 'Poblacion 5', 'Poblacion 6',
    'Poblacion 7', 'Poblacion 8', 'Pulantubig', 'Tabuctubig', 'Taclobo', 'Talay',
];

const SEED_CATEGORIES = [
    'house_cleaning', 'laundry', 'gardening', 'car_wash', 'plumbing', 'repairs', 'errands_delivery', 'tutoring', 'others',
];

/**
 * Row counts of every table the seeders touch, used to prove idempotency.
 *
 * @return array<string, int>
 */
function seededCounts(): array
{
    $counts = [];
    foreach (['categories', 'barangays', 'settings', 'moderation_words', 'users', 'wallets', 'user_stats', 'admin_users'] as $table) {
        $counts[$table] = DB::table($table)->count();
    }

    return $counts;
}

function setOwnerAdminConfig(?string $name, ?string $email, ?string $password): void
{
    config(['bayanihan.owner_admin' => ['name' => $name, 'email' => $email, 'password' => $password]]);
}

beforeEach(function () {
    // The developer's .env may define ADMIN_OWNER_*; start every test with none.
    setOwnerAdminConfig(null, null, null);
});

it('runs the database seeder without error', function () {
    $this->seed();

    expect(DB::table('categories')->count())->toBeGreaterThan(0);
});

it('seeds the nine categories with their keys', function () {
    $this->seed();

    expect(DB::table('categories')->orderBy('sort')->pluck('key')->all())->toEqualCanonicalizing(SEED_CATEGORIES)
        ->and(DB::table('categories')->count())->toBe(9);
});

it('seeds every category as active with labels, an icon and a unique sort order', function () {
    $this->seed();

    $rows = DB::table('categories')->get();

    expect($rows->every(fn ($c) => (bool) $c->active && $c->label_en !== '' && $c->label_fil !== '' && $c->icon !== ''))->toBeTrue()
        ->and($rows->pluck('sort')->unique())->toHaveCount(9);
});

it('seeds the thirty Dumaguete barangays with the documented names', function () {
    $this->seed();

    expect(DB::table('barangays')->pluck('name')->all())->toEqualCanonicalizing(SEED_BARANGAYS)
        ->and(DB::table('barangays')->count())->toBe(30);
});

it('seeds every barangay as active in the dumaguete municipality', function () {
    $this->seed();

    expect(DB::table('barangays')->where('municipality', 'dumaguete')->where('active', true)->count())->toBe(30);
});

it('seeds each barangay with a center point near Dumaguete and a positive radius', function () {
    $this->seed();

    foreach (Barangay::all() as $barangay) {
        expect($barangay->center)->toBeInstanceOf(Point::class)
            ->and($barangay->center->latitude)->toEqualWithDelta(9.3068, 0.1)
            ->and($barangay->center->longitude)->toEqualWithDelta(123.3054, 0.1)
            ->and($barangay->radius_m)->toBeGreaterThan(0);
    }
});

it('seeds exactly the five settings keys', function () {
    $this->seed();

    expect(DB::table('settings')->pluck('key')->all())->toEqualCanonicalizing(['fees', 'limits', 'timers', 'location', 'app']);
});

it('seeds the :key setting with the documented value', function (string $key, array $expected) {
    $this->seed();

    $value = json_decode(DB::table('settings')->where('key', $key)->value('value'), true);

    expect($value)->toEqual($expected);
})->with([
    'fees (rate_percent instead of rate)' => ['fees', ['rate_percent' => 5, 'min' => 10, 'cash_out_fee' => 15, 'cash_out_min' => 100, 'cash_in_min' => 50, 'cash_outs_per_day' => 1]],
    'limits' => ['limits', ['tier1_max_task' => 1000, 'tier2_max_task' => 5000, 'task_min' => 50, 'max_applicants' => 30, 'max_shortlist' => 5, 'max_questions' => 3, 'max_reopens' => 2, 'max_open_tasks_per_user' => 5]],
    'timers' => ['timers', ['auto_release_hours' => 24, 'dispute_hours' => 72, 'pick_reminder_hours' => 24, 'chat_lock_days' => 7, 'pin_hide_days' => 7]],
    'location' => ['location', ['approx_offset_min_m' => 100, 'approx_offset_max_m' => 300, 'checkin_flag_m' => 500]],
    'app' => ['app', ['min_app_version' => '1.0.0', 'maintenance_mode' => false]],
]);

it('keeps the platform user phone in config', function () {
    expect(config('bayanihan.platform_user_phone'))->toBe('+630000000000');
});

it('seeds the platform user as a closed account named Bayanihan', function () {
    $this->seed();

    $user = DB::table('users')->where('phone', config('bayanihan.platform_user_phone'))->first();

    expect($user)->not->toBeNull()
        ->and($user->display_name)->toBe('Bayanihan')
        ->and($user->status)->toBe('closed')
        ->and(strlen($user->ulid))->toBe(26);
});

it('seeds the platform user with a zero-balance wallet', function () {
    $this->seed();

    $userId = DB::table('users')->where('phone', config('bayanihan.platform_user_phone'))->value('id');
    $wallet = DB::table('wallets')->where('user_id', $userId)->first();

    expect($wallet)->not->toBeNull()
        ->and([$wallet->available, $wallet->locked, $wallet->pending_cash_out, $wallet->lifetime_earned, $wallet->lifetime_cash_in])
        ->each->toBe(0);
});

it('seeds the platform user with a user_stats row', function () {
    $this->seed();

    $userId = DB::table('users')->where('phone', config('bayanihan.platform_user_phone'))->value('id');

    expect(DB::table('user_stats')->where('user_id', $userId)->count())->toBe(1);
});

it('seeds no moderation words', function () {
    $this->seed();

    expect(DB::table('moderation_words')->count())->toBe(0);
});

it('seeds only the platform user, wallet and stats among user tables', function () {
    $this->seed();

    expect(DB::table('users')->count())->toBe(1)
        ->and(DB::table('wallets')->count())->toBe(1)
        ->and(DB::table('user_stats')->count())->toBe(1);
});

it('gives identical row counts when seeded twice', function () {
    setOwnerAdminConfig('Owner', 'owner@example.test', 'correct-horse-battery');

    $this->seed();
    $first = seededCounts();
    $this->seed();

    expect(seededCounts())->toBe($first);
});

it('does not create an owner admin when the owner admin config is unset', function () {
    $this->seed();

    expect(DB::table('admin_users')->count())->toBe(0);
});

it('does not create an owner admin when only some owner admin config is set', function () {
    setOwnerAdminConfig('Owner', 'owner@example.test', null);

    $this->seed();

    expect(DB::table('admin_users')->count())->toBe(0);
});

it('creates an active owner admin from config', function () {
    setOwnerAdminConfig('Dona Owner', 'owner@example.test', 'correct-horse-battery');

    $this->seed();

    $admin = DB::table('admin_users')->where('email', 'owner@example.test')->first();

    expect($admin)->not->toBeNull()
        ->and($admin->name)->toBe('Dona Owner')
        ->and($admin->role)->toBe('owner')
        ->and((bool) $admin->active)->toBeTrue();
});

it('stores the owner admin password hashed', function () {
    setOwnerAdminConfig('Dona Owner', 'owner@example.test', 'correct-horse-battery');

    $this->seed();

    $stored = DB::table('admin_users')->where('email', 'owner@example.test')->value('password');

    expect($stored)->not->toBe('correct-horse-battery')
        ->and(Hash::check('correct-horse-battery', $stored))->toBeTrue();
});

it('does not duplicate the owner admin when seeded twice', function () {
    setOwnerAdminConfig('Dona Owner', 'owner@example.test', 'correct-horse-battery');

    $this->seed();
    $this->seed();

    expect(DB::table('admin_users')->where('email', 'owner@example.test')->count())->toBe(1);
});
