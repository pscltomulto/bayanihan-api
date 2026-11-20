<?php

use App\Models\Barangay;
use App\Models\User;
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

it('seeds exactly the seven settings keys', function () {
    $this->seed();

    expect(DB::table('settings')->pluck('key')->all())->toEqualCanonicalizing(['fees', 'limits', 'timers', 'location', 'app', 'fraud', 'retention']);
});

it('seeds the :key setting with the documented value', function (string $key, array $expected) {
    $this->seed();

    $value = json_decode(DB::table('settings')->where('key', $key)->value('value'), true);

    expect($value)->toEqual($expected);
})->with([
    'fees (rate_percent instead of rate)' => ['fees', ['rate_percent' => 5, 'min' => 10, 'cash_out_fee' => 15, 'cash_out_min' => 100, 'cash_in_min' => 50, 'cash_outs_per_day' => 1]],
    'limits (OTP keys per decision 0003, task keys per decision 0004, proof photos per decision 0006, dispute photos and report hiding per decision 0007, adjustment approval per decision 0008, cash-in, cash-out and payout account limits per decision 0009)' => ['limits', ['tier1_max_task' => 1000, 'tier2_max_task' => 5000, 'task_min' => 50, 'max_applicants' => 15, 'max_shortlist' => 5, 'max_questions' => 3, 'max_reopens' => 2, 'max_open_tasks_per_user' => 5, 'otp_per_phone_hour' => 3, 'otp_per_device_hour' => 5, 'otp_per_ip_hour' => 20, 'otp_verify_per_phone_hour' => 10, 'otp_verify_per_ip_hour' => 30, 'otp_verify_fail_per_phone_day' => 20, 'otp_global_hour' => 300, 'otp_global_day' => 2000, 'task_deadline_min_minutes' => 60, 'task_deadline_max_days' => 30, 'max_task_photos' => 4, 'max_application_photos' => 3, 'max_proof_photos' => 4, 'max_dispute_photos' => 4, 'report_hide_count' => 3, 'adjustment_approval_over' => 1000, 'cash_in_max' => 10000, 'cash_in_daily_max' => 20000, 'max_pending_cash_ins' => 3, 'cash_out_max' => 10000, 'max_payout_accounts' => 3, 'payout_max_retries' => 3]],
    'timers (reminder hours and chat image purge per decision 0006, rating, dispute and no-start timers per decision 0007, no-start floor and cancel-request cooldown per its fix round 1, adjustment request expiry per decision 0008, checkout expiry, payout account cooldown and failed payout refund per decision 0009, ID image purge per decision 0010)' => ['timers', ['auto_release_hours' => 24, 'dispute_hours' => 72, 'pick_reminder_hours' => 24, 'chat_lock_days' => 7, 'pin_hide_days' => 7, 'deadline_reminder_hours' => 6, 'auto_release_warning_hours' => 2, 'chat_image_purge_days' => 30, 'rating_window_days' => 14, 'rating_reveal_days' => 7, 'dispute_response_hours' => 24, 'no_start_hours' => 48, 'no_start_min_hours' => 2, 'cancel_request_cooldown_hours' => 12, 'adjustment_request_hours' => 72, 'cash_in_expiry_minutes' => 60, 'payout_account_cooldown_hours' => 24, 'failed_payout_refund_hours' => 24, 'id_image_purge_days' => 90]],
    'location' => ['location', ['approx_offset_min_m' => 100, 'approx_offset_max_m' => 300, 'checkin_flag_m' => 500]],
    'app' => ['app', ['min_app_version' => '1.0.0', 'maintenance_mode' => false]],
    'fraud (pair-trading rule per decision 0008, Q19; fast cash-out window per decision 0009)' => ['fraud', ['pair_tasks' => 3, 'pair_days' => 30, 'fast_cash_out_hours' => 24]],
    'retention (webhook retention per decision 0010)' => ['retention', ['invalid_webhook_days' => 30, 'webhook_payload_days' => 180]],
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

// ---------------------------------------------------------------------------
// Re-seeding never overwrites (code review, round 2)
// ---------------------------------------------------------------------------

it('never overwrites an edited barangay on re-seed, and restores a missing one', function () {
    $this->seed();

    $piapi = Barangay::query()->where('key', 'piapi')->firstOrFail();
    DB::table('barangays')->where('id', $piapi->id)->update([
        'name' => 'Piapi (edited)',
        'center' => DB::raw('ST_SRID(POINT(123.0, 9.0), 4326)'),
        'radius_m' => 1500,
        'active' => false,
    ]);
    DB::table('barangays')->where('key', 'daro')->delete();

    $this->seed();

    $after = Barangay::query()->findOrFail($piapi->id);

    expect($after->name)->toBe('Piapi (edited)')
        ->and($after->radius_m)->toBe(1500)
        ->and($after->active)->toBeFalse()
        ->and($after->center->latitude)->toEqualWithDelta(9.0, 0.000001)
        ->and(Barangay::query()->where('key', 'daro')->exists())->toBeTrue()
        ->and(Barangay::query()->count())->toBe(30);
});

it('refuses to seed placeholder barangays into an empty production table', function () {
    app()->detectEnvironment(fn () => 'production');

    try {
        $this->artisan('db:seed', ['--class' => 'Database\\Seeders\\BarangaySeeder', '--force' => true])
            ->expectsOutputToContain('Barangays not seeded')
            ->assertSuccessful();
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }

    expect(Barangay::query()->count())->toBe(0);
});

it('warns about every placeholder barangay it adds to a populated production table', function () {
    $this->seed();
    DB::table('barangays')->where('key', 'daro')->delete();

    app()->detectEnvironment(fn () => 'production');

    try {
        $this->artisan('db:seed', ['--class' => 'Database\\Seeders\\BarangaySeeder', '--force' => true])
            ->expectsOutputToContain('Barangay Daro added with a placeholder center')
            ->assertSuccessful();
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }

    expect(Barangay::query()->count())->toBe(30);
});

it('merges only missing setting keys into an existing row', function () {
    $this->seed();
    DB::table('settings')->where('key', 'fees')->update(['value' => json_encode(['rate_percent' => 7, 'custom' => 'kept'])]);

    $this->seed();

    $fees = json_decode((string) DB::table('settings')->where('key', 'fees')->value('value'), true);

    expect($fees['rate_percent'])->toBe(7)
        ->and($fees['custom'])->toBe('kept')
        ->and($fees['min'])->toBe(10)
        ->and($fees['cash_out_fee'])->toBe(15)
        ->and(array_keys($fees))->toContain('cash_in_min', 'cash_out_min', 'cash_outs_per_day');
});

it('does not create a second platform user when the first is soft-deleted', function () {
    $this->seed();
    User::query()->where('phone', config('bayanihan.platform_user_phone'))->firstOrFail()->delete();

    $this->seed();

    expect(User::withTrashed()->where('phone', config('bayanihan.platform_user_phone'))->count())->toBe(1)
        ->and(DB::table('wallets')->count())->toBe(1);
});

it('never overwrites an edited category on re-seed, and restores a missing one', function () {
    $this->seed();

    DB::table('categories')->where('key', 'laundry')->update([
        'label_en' => 'Laundry (edited)', 'label_fil' => 'Laba', 'icon' => 'custom', 'sort' => 999, 'active' => false,
    ]);
    DB::table('categories')->where('key', 'tutoring')->delete();

    $this->seed();

    $laundry = DB::table('categories')->where('key', 'laundry')->first();

    expect($laundry->label_en)->toBe('Laundry (edited)')
        ->and($laundry->label_fil)->toBe('Laba')
        ->and($laundry->icon)->toBe('custom')
        ->and((int) $laundry->sort)->toBe(999)
        ->and((bool) $laundry->active)->toBeFalse()
        ->and(DB::table('categories')->where('key', 'tutoring')->exists())->toBeTrue()
        ->and(DB::table('categories')->count())->toBe(9);
});

it('warns, without writing the wallet, when the platform wallet is not cash-out frozen', function () {
    $this->seed();
    $userId = DB::table('users')->where('phone', config('bayanihan.platform_user_phone'))->value('id');
    DB::table('wallets')->where('user_id', $userId)->update(['cash_out_frozen' => false]);
    $before = DB::table('wallets')->where('user_id', $userId)->first();

    $this->artisan('db:seed', ['--class' => 'Database\\Seeders\\PlatformUserSeeder'])
        ->expectsOutputToContain('The platform wallet is not cash-out frozen')
        ->assertSuccessful();

    expect(DB::table('wallets')->where('user_id', $userId)->first())->toEqual($before);
});

it('does not warn when the platform wallet is cash-out frozen', function () {
    $this->seed();

    $this->artisan('db:seed', ['--class' => 'Database\\Seeders\\PlatformUserSeeder'])
        ->doesntExpectOutputToContain('not cash-out frozen')
        ->assertSuccessful();
});
