<?php

use App\Models\Setting;
use App\Support\Settings;
use Database\Seeders\SettingSeeder;
use Illuminate\Support\Facades\DB;

/*
| The seeder merges with PHP's array union, which keeps every stored key. The
| owner's cap of 15 therefore needs an explicit upgrade step: a stored value
| equal to the old default (30) is replaced, any other stored value is an owner
| edit and stays.
*/

function storedLimits(): array
{
    return json_decode((string) DB::table('settings')->where('key', 'limits')->value('value'), true);
}

function storeLimits(array $limits): void
{
    (Setting::query()->find('limits') ?? new Setting)->forceFill(['key' => 'limits', 'value' => $limits])->save();
}

it('seeds a fresh database with a cap of 15 applicants and 3 application photos', function () {
    (new SettingSeeder)->run();

    expect(storedLimits()['max_applicants'])->toBe(15)
        ->and(storedLimits()['max_application_photos'])->toBe(3);
});

it('replaces a stored 30 with 15, keeps an owner-changed max_shortlist and adds max_application_photos', function () {
    storeLimits(['max_applicants' => 30, 'max_shortlist' => 7, 'tier1_max_task' => 777]);

    (new SettingSeeder)->run();

    $limits = storedLimits();
    expect($limits['max_applicants'])->toBe(15)
        ->and($limits['max_shortlist'])->toBe(7)
        ->and($limits['tier1_max_task'])->toBe(777)
        ->and($limits['max_application_photos'])->toBe(3);
});

it('keeps an owner value of 20 for max_applicants', function () {
    storeLimits(['max_applicants' => 20]);

    (new SettingSeeder)->run();

    expect(storedLimits()['max_applicants'])->toBe(20);
});

it('keeps an owner value of 15 or 40 for max_applicants, anything but the old default (:dataset)', function (int $owner) {
    storeLimits(['max_applicants' => $owner]);

    (new SettingSeeder)->run();

    expect(storedLimits()['max_applicants'])->toBe($owner);
})->with([15, 40, 29, 31]);

it('keeps an owner value of max_application_photos', function () {
    storeLimits(['max_application_photos' => 2]);

    (new SettingSeeder)->run();

    expect(storedLimits()['max_application_photos'])->toBe(2);
});

it('changes nothing when the seeder runs a second time', function () {
    storeLimits(['max_applicants' => 30, 'max_shortlist' => 7]);
    (new SettingSeeder)->run();
    $first = DB::table('settings')->orderBy('key')->get(['key', 'value'])->all();

    (new SettingSeeder)->run();

    expect(DB::table('settings')->orderBy('key')->get(['key', 'value'])->all())->toEqual($first);
});

it('keeps a cap the owner edits after the upgrade ran once', function () {
    storeLimits(['max_applicants' => 30]);
    (new SettingSeeder)->run();
    expect(storedLimits()['max_applicants'])->toBe(15);

    storeLimits(['max_applicants' => 25] + storedLimits());
    (new SettingSeeder)->run();

    expect(storedLimits()['max_applicants'])->toBe(25);
});

it('makes Settings::get see 15 right after the upgrade', function () {
    storeLimits(['max_applicants' => 30]);
    expect(Settings::get('limits.max_applicants'))->toBe(30);

    (new SettingSeeder)->run();

    expect(Settings::get('limits.max_applicants'))->toBe(15)
        ->and(Settings::get('limits.max_application_photos'))->toBe(3);
});

it('does not touch the other settings groups when upgrading limits', function () {
    (new Setting)->forceFill(['key' => 'fees', 'value' => ['rate_percent' => 7, 'max_applicants' => 30]])->save();

    (new SettingSeeder)->run();

    $fees = json_decode((string) DB::table('settings')->where('key', 'fees')->value('value'), true);
    expect($fees['rate_percent'])->toBe(7)
        ->and($fees['max_applicants'])->toBe(30);
});

// --- Phase 6 (plan task 1) -------------------------------------------------------------

function storedSetting(string $key): array
{
    return json_decode((string) DB::table('settings')->where('key', $key)->value('value'), true);
}

it('seeds a fresh database with max_proof_photos 4, deadline_reminder_hours 6 and auto_release_warning_hours 2', function () {
    (new SettingSeeder)->run();

    expect(storedSetting('limits')['max_proof_photos'] ?? null)->toBe(4)
        ->and(storedSetting('timers')['deadline_reminder_hours'] ?? null)->toBe(6)
        ->and(storedSetting('timers')['auto_release_warning_hours'] ?? null)->toBe(2);
});

it('adds the Phase 6 keys to stored limits and timers rows and keeps the owner-edited values', function () {
    storeLimits(['max_task_photos' => 3]);
    (new Setting)->forceFill(['key' => 'timers', 'value' => ['auto_release_hours' => 12, 'chat_lock_days' => 5]])->save();

    (new SettingSeeder)->run();

    $limits = storedSetting('limits');
    $timers = storedSetting('timers');
    expect($limits['max_proof_photos'] ?? null)->toBe(4)
        ->and($limits['max_task_photos'])->toBe(3)
        ->and($timers['auto_release_hours'])->toBe(12)
        ->and($timers['chat_lock_days'])->toBe(5)
        ->and($timers['deadline_reminder_hours'] ?? null)->toBe(6)
        ->and($timers['auto_release_warning_hours'] ?? null)->toBe(2)
        ->and(Settings::get('timers.auto_release_warning_hours'))->toBe(2);
});

it('keeps an owner value of the Phase 6 keys', function () {
    storeLimits(['max_proof_photos' => 2]);
    (new Setting)->forceFill(['key' => 'timers', 'value' => ['deadline_reminder_hours' => 3]])->save();

    (new SettingSeeder)->run();

    expect(storedSetting('limits')['max_proof_photos'])->toBe(2)
        ->and(storedSetting('timers')['deadline_reminder_hours'])->toBe(3)
        ->and(storedSetting('timers')['auto_release_warning_hours'] ?? null)->toBe(2);
});

it('changes nothing on a second run after adding the Phase 6 keys', function () {
    (new Setting)->forceFill(['key' => 'timers', 'value' => ['auto_release_hours' => 12]])->save();
    (new SettingSeeder)->run();
    $first = DB::table('settings')->orderBy('key')->get(['key', 'value'])->all();

    expect(storedSetting('timers')['auto_release_warning_hours'] ?? null)->toBe(2);

    (new SettingSeeder)->run();

    expect(DB::table('settings')->orderBy('key')->get(['key', 'value'])->all())->toEqual($first);
});

// --- Fix round 1 (J): chat image purge -------------------------------------------------

const CHAT_IMAGE_PURGE_MIGRATION = 'database/migrations/2026_11_05_100001_add_chat_image_purge_days_setting.php';

it('seeds a fresh database with chat_image_purge_days 30', function () {
    (new SettingSeeder)->run();

    expect(storedSetting('timers')['chat_image_purge_days'] ?? null)->toBe(30);
});

it('adds chat_image_purge_days to a stored timers row through the seeder and keeps an owner value', function () {
    (new Setting)->forceFill(['key' => 'timers', 'value' => ['auto_release_hours' => 12]])->save();
    (new SettingSeeder)->run();

    expect(storedSetting('timers')['chat_image_purge_days'] ?? null)->toBe(30)
        ->and(storedSetting('timers')['auto_release_hours'])->toBe(12);

    Setting::query()->find('timers')->forceFill(['value' => ['chat_image_purge_days' => 45] + storedSetting('timers')])->save();
    (new SettingSeeder)->run();

    expect(storedSetting('timers')['chat_image_purge_days'])->toBe(45);
});

it('upgrades an existing timers row with chat_image_purge_days 30 on migrate, keeping every stored value', function () {
    (new Setting)->forceFill(['key' => 'timers', 'value' => ['auto_release_hours' => 12, 'chat_lock_days' => 5]])->save();
    expect(Settings::get('timers.chat_image_purge_days'))->toBeNull();

    (require base_path(CHAT_IMAGE_PURGE_MIGRATION))->up();

    expect(storedSetting('timers'))->toEqual(['auto_release_hours' => 12, 'chat_lock_days' => 5, 'chat_image_purge_days' => 30])
        ->and(Settings::get('timers.chat_image_purge_days'))->toBe(30);
});

it('keeps an owner value and adds no row on migrate', function () {
    (require base_path(CHAT_IMAGE_PURGE_MIGRATION))->up();
    expect(DB::table('settings')->where('key', 'timers')->exists())->toBeFalse();

    (new Setting)->forceFill(['key' => 'timers', 'value' => ['chat_image_purge_days' => 60]])->save();
    (require base_path(CHAT_IMAGE_PURGE_MIGRATION))->up();
    (require base_path(CHAT_IMAGE_PURGE_MIGRATION))->up();

    expect(storedSetting('timers'))->toBe(['chat_image_purge_days' => 60]);
});

// --- Phase 7 (plan task 1) -------------------------------------------------------------

const PHASE_7_TIMERS = ['rating_window_days' => 14, 'rating_reveal_days' => 7, 'dispute_response_hours' => 24, 'no_start_hours' => 48];

const PHASE_7_LIMITS = ['max_dispute_photos' => 4, 'report_hide_count' => 3];

function phase7SettingsMigration(): string
{
    $files = glob(base_path('database/migrations/*_add_phase_7_settings.php')) ?: [];
    expect($files)->toHaveCount(1, 'Expected one *_add_phase_7_settings migration');

    return $files[0];
}

it('seeds a fresh database with the six Phase 7 keys', function () {
    (new SettingSeeder)->run();

    expect(array_intersect_key(storedSetting('timers'), PHASE_7_TIMERS))->toEqual(PHASE_7_TIMERS)
        ->and(array_intersect_key(storedSetting('limits'), PHASE_7_LIMITS))->toEqual(PHASE_7_LIMITS)
        ->and(Settings::get('timers.rating_window_days'))->toBe(14)
        ->and(Settings::get('limits.report_hide_count'))->toBe(3);
});

it('adds the Phase 7 keys to stored timers and limits rows through the seeder and keeps owner-edited values', function () {
    (new Setting)->forceFill(['key' => 'timers', 'value' => ['auto_release_hours' => 12, 'dispute_hours' => 48]])->save();
    storeLimits(['max_proof_photos' => 2]);

    (new SettingSeeder)->run();

    $timers = storedSetting('timers');
    $limits = storedSetting('limits');
    expect($timers['auto_release_hours'])->toBe(12)
        ->and($timers['dispute_hours'])->toBe(48)
        ->and(array_intersect_key($timers, PHASE_7_TIMERS))->toEqual(PHASE_7_TIMERS)
        ->and($limits['max_proof_photos'])->toBe(2)
        ->and(array_intersect_key($limits, PHASE_7_LIMITS))->toEqual(PHASE_7_LIMITS);
});

it('keeps an owner value of each Phase 7 key on the seeder', function () {
    (new Setting)->forceFill(['key' => 'timers', 'value' => ['rating_window_days' => 10, 'no_start_hours' => 24]])->save();
    storeLimits(['report_hide_count' => 5]);

    (new SettingSeeder)->run();

    expect(storedSetting('timers')['rating_window_days'])->toBe(10)
        ->and(storedSetting('timers')['no_start_hours'])->toBe(24)
        ->and(storedSetting('timers')['rating_reveal_days'] ?? null)->toBe(7)
        ->and(storedSetting('limits')['report_hide_count'])->toBe(5)
        ->and(storedSetting('limits')['max_dispute_photos'] ?? null)->toBe(4);
});

it('upgrades existing timers and limits rows on migrate, keeping every stored value', function () {
    (new Setting)->forceFill(['key' => 'timers', 'value' => ['auto_release_hours' => 12, 'chat_lock_days' => 5]])->save();
    storeLimits(['max_proof_photos' => 3]);
    expect(Settings::get('timers.no_start_hours'))->toBeNull();

    (require phase7SettingsMigration())->up();

    expect(storedSetting('timers'))->toEqual(['auto_release_hours' => 12, 'chat_lock_days' => 5] + PHASE_7_TIMERS)
        ->and(storedSetting('limits'))->toEqual(['max_proof_photos' => 3] + PHASE_7_LIMITS)
        ->and(Settings::get('timers.no_start_hours'))->toBe(48)
        ->and(Settings::get('limits.max_dispute_photos'))->toBe(4);
});

it('keeps an owner value, adds no row and changes nothing on a second migrate', function () {
    (require phase7SettingsMigration())->up();
    expect(DB::table('settings')->whereIn('key', ['timers', 'limits'])->exists())->toBeFalse();

    (new Setting)->forceFill(['key' => 'timers', 'value' => ['rating_reveal_days' => 3]])->save();
    (require phase7SettingsMigration())->up();
    $first = DB::table('settings')->orderBy('key')->get(['key', 'value'])->all();
    (require phase7SettingsMigration())->up();

    expect(storedSetting('timers'))->toEqual(['rating_reveal_days' => 3, 'rating_window_days' => 14, 'dispute_response_hours' => 24, 'no_start_hours' => 48])
        ->and(DB::table('settings')->orderBy('key')->get(['key', 'value'])->all())->toEqual($first);
});

it('changes nothing on a second seeder run after adding the Phase 7 keys', function () {
    (new Setting)->forceFill(['key' => 'timers', 'value' => ['auto_release_hours' => 12]])->save();
    (new SettingSeeder)->run();
    $first = DB::table('settings')->orderBy('key')->get(['key', 'value'])->all();

    (new SettingSeeder)->run();

    expect(DB::table('settings')->orderBy('key')->get(['key', 'value'])->all())->toEqual($first)
        ->and(storedSetting('timers')['rating_window_days'] ?? null)->toBe(14);
});

// --- Phase 7 fix round 1 (E): no-start grace floor ---------------------------------------

const NO_START_MIN_MIGRATION = 'database/migrations/2026_11_06_100001_add_no_start_min_hours_setting.php';

it('seeds a fresh database with no_start_min_hours 2', function () {
    (new SettingSeeder)->run();

    expect(storedSetting('timers')['no_start_min_hours'] ?? null)->toBe(2)
        ->and(Settings::get('timers.no_start_min_hours'))->toBe(2);
});

it('adds no_start_min_hours to a stored timers row through the seeder and keeps an owner value', function () {
    (new Setting)->forceFill(['key' => 'timers', 'value' => ['no_start_hours' => 24]])->save();
    (new SettingSeeder)->run();

    expect(storedSetting('timers')['no_start_min_hours'] ?? null)->toBe(2)
        ->and(storedSetting('timers')['no_start_hours'])->toBe(24);

    Setting::query()->find('timers')->forceFill(['value' => ['no_start_min_hours' => 4] + storedSetting('timers')])->save();
    (new SettingSeeder)->run();

    expect(storedSetting('timers')['no_start_min_hours'])->toBe(4);
});

it('upgrades an existing timers row with no_start_min_hours 2 on migrate, keeping every stored value', function () {
    (new Setting)->forceFill(['key' => 'timers', 'value' => ['auto_release_hours' => 12, 'no_start_hours' => 24]])->save();
    expect(Settings::get('timers.no_start_min_hours'))->toBeNull();

    (require base_path(NO_START_MIN_MIGRATION))->up();

    expect(storedSetting('timers'))->toEqual(['auto_release_hours' => 12, 'no_start_hours' => 24, 'no_start_min_hours' => 2])
        ->and(Settings::get('timers.no_start_min_hours'))->toBe(2);
});

it('keeps an owner no_start_min_hours and adds no row on migrate', function () {
    (require base_path(NO_START_MIN_MIGRATION))->up();
    expect(DB::table('settings')->where('key', 'timers')->exists())->toBeFalse();

    (new Setting)->forceFill(['key' => 'timers', 'value' => ['no_start_min_hours' => 6]])->save();
    (require base_path(NO_START_MIN_MIGRATION))->up();
    (require base_path(NO_START_MIN_MIGRATION))->up();

    expect(storedSetting('timers'))->toBe(['no_start_min_hours' => 6]);
});

// --- Phase 7 fix round 1 (F): cancel-request cooldown ------------------------------------

const CANCEL_COOLDOWN_MIGRATION = 'database/migrations/2026_11_06_100003_add_cancel_request_cooldown_hours_setting.php';

it('seeds a fresh database with cancel_request_cooldown_hours 12', function () {
    (new SettingSeeder)->run();

    expect(storedSetting('timers')['cancel_request_cooldown_hours'] ?? null)->toBe(12)
        ->and(Settings::get('timers.cancel_request_cooldown_hours'))->toBe(12);
});

it('adds cancel_request_cooldown_hours to a stored timers row through the seeder and keeps an owner value', function () {
    (new Setting)->forceFill(['key' => 'timers', 'value' => ['no_start_hours' => 24]])->save();
    (new SettingSeeder)->run();

    expect(storedSetting('timers')['cancel_request_cooldown_hours'] ?? null)->toBe(12)
        ->and(storedSetting('timers')['no_start_hours'])->toBe(24);

    Setting::query()->find('timers')->forceFill(['value' => ['cancel_request_cooldown_hours' => 6] + storedSetting('timers')])->save();
    (new SettingSeeder)->run();

    expect(storedSetting('timers')['cancel_request_cooldown_hours'])->toBe(6);
});

it('upgrades an existing timers row with cancel_request_cooldown_hours 12 on migrate, keeping every stored value', function () {
    (new Setting)->forceFill(['key' => 'timers', 'value' => ['auto_release_hours' => 12, 'no_start_hours' => 24]])->save();
    expect(Settings::get('timers.cancel_request_cooldown_hours'))->toBeNull();

    (require base_path(CANCEL_COOLDOWN_MIGRATION))->up();

    expect(storedSetting('timers'))->toEqual(['auto_release_hours' => 12, 'no_start_hours' => 24, 'cancel_request_cooldown_hours' => 12])
        ->and(Settings::get('timers.cancel_request_cooldown_hours'))->toBe(12);
});

it('keeps an owner cancel_request_cooldown_hours and adds no row on migrate', function () {
    (require base_path(CANCEL_COOLDOWN_MIGRATION))->up();
    expect(DB::table('settings')->where('key', 'timers')->exists())->toBeFalse();

    (new Setting)->forceFill(['key' => 'timers', 'value' => ['cancel_request_cooldown_hours' => 24]])->save();
    (require base_path(CANCEL_COOLDOWN_MIGRATION))->up();
    (require base_path(CANCEL_COOLDOWN_MIGRATION))->up();

    expect(storedSetting('timers'))->toBe(['cancel_request_cooldown_hours' => 24]);
});
