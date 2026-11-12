<?php

use App\Models\Setting;
use App\Support\Settings;
use Database\Seeders\SettingSeeder;
use Illuminate\Support\Facades\DB;

/*
| Plan task 1: the two Phase 8 settings, seeded and added to stored rows by
| one *_add_phase_8_settings migration (precedent 2026_11_05_200001), which
| keeps every stored value and adds no row.
*/

function phase8Stored(string $key): array
{
    return json_decode((string) DB::table('settings')->where('key', $key)->value('value'), true);
}

function phase8SettingsMigration(): string
{
    $files = glob(base_path('database/migrations/*_add_phase_8_settings.php')) ?: [];
    expect($files)->toHaveCount(1, 'Expected one *_add_phase_8_settings migration');

    return $files[0];
}

it('seeds a fresh database with adjustment_approval_over 1000 and adjustment_request_hours 72', function () {
    (new SettingSeeder)->run();
    Settings::flush();

    expect(phase8Stored('limits')['adjustment_approval_over'] ?? null)->toBe(1000)
        ->and(phase8Stored('timers')['adjustment_request_hours'] ?? null)->toBe(72)
        ->and(Settings::get('limits.adjustment_approval_over'))->toBe(1000)
        ->and(Settings::get('timers.adjustment_request_hours'))->toBe(72);
});

it('adds both keys to stored rows through the seeder and keeps owner values', function () {
    (new Setting)->forceFill(['key' => 'limits', 'value' => ['adjustment_approval_over' => 500, 'task_min' => 60]])->save();
    (new Setting)->forceFill(['key' => 'timers', 'value' => ['auto_release_hours' => 12]])->save();

    (new SettingSeeder)->run();

    expect(phase8Stored('limits')['adjustment_approval_over'])->toBe(500)
        ->and(phase8Stored('limits')['task_min'])->toBe(60)
        ->and(phase8Stored('timers')['adjustment_request_hours'] ?? null)->toBe(72)
        ->and(phase8Stored('timers')['auto_release_hours'])->toBe(12);
});

it('upgrades existing limits and timers rows on migrate, keeping every stored value', function () {
    (new Setting)->forceFill(['key' => 'limits', 'value' => ['report_hide_count' => 4]])->save();
    (new Setting)->forceFill(['key' => 'timers', 'value' => ['dispute_hours' => 48]])->save();

    (require phase8SettingsMigration())->up();
    Settings::flush();

    expect(phase8Stored('limits'))->toEqual(['report_hide_count' => 4, 'adjustment_approval_over' => 1000])
        ->and(phase8Stored('timers'))->toEqual(['dispute_hours' => 48, 'adjustment_request_hours' => 72])
        ->and(Settings::get('limits.adjustment_approval_over'))->toBe(1000);
});

it('keeps an owner value, adds no row and changes nothing on a second migrate', function () {
    (require phase8SettingsMigration())->up();
    expect(DB::table('settings')->whereIn('key', ['limits', 'timers'])->exists())->toBeFalse();

    (new Setting)->forceFill(['key' => 'limits', 'value' => ['adjustment_approval_over' => 2000]])->save();
    (require phase8SettingsMigration())->up();
    $first = DB::table('settings')->orderBy('key')->get(['key', 'value'])->all();
    (require phase8SettingsMigration())->up();

    expect(phase8Stored('limits'))->toBe(['adjustment_approval_over' => 2000])
        ->and(DB::table('settings')->orderBy('key')->get(['key', 'value'])->all())->toEqual($first);
});

/*
| Plan task 13 (Q19): the fraud group, {pair_tasks: 3, pair_days: 30}, seeded
| and added to an already seeded database by one *_add_fraud_settings
| migration: it inserts the fraud row when other settings exist and it is
| missing, adds missing keys to a stored fraud row, keeps every stored value,
| and adds nothing to an empty settings table (the seeder fills that one).
*/

function fraudSettingsMigration(): string
{
    $files = glob(base_path('database/migrations/*_add_fraud_settings.php')) ?: [];
    expect($files)->toHaveCount(1, 'Expected one *_add_fraud_settings migration');

    return $files[0];
}

it('seeds a fresh database with fraud.pair_tasks 3 and fraud.pair_days 30', function () {
    (new SettingSeeder)->run();
    Settings::flush();

    expect(phase8Stored('fraud'))->toBe(['pair_days' => 30, 'pair_tasks' => 3, 'fast_cash_out_hours' => 24])
        ->and(Settings::get('fraud.pair_tasks'))->toBe(3)
        ->and(Settings::get('fraud.pair_days'))->toBe(30);
});

it('adds the fraud row to a seeded database on migrate and leaves the other groups alone', function () {
    (new Setting)->forceFill(['key' => 'limits', 'value' => ['report_hide_count' => 4]])->save();

    (require fraudSettingsMigration())->up();
    Settings::flush();

    expect(phase8Stored('fraud'))->toEqual(['pair_tasks' => 3, 'pair_days' => 30])
        ->and(phase8Stored('limits'))->toEqual(['report_hide_count' => 4])
        ->and(Settings::get('fraud.pair_days'))->toBe(30);
});

it('keeps stored fraud values, adds a missing key, and changes nothing on a second migrate', function () {
    (new Setting)->forceFill(['key' => 'fraud', 'value' => ['pair_tasks' => 5]])->save();

    (require fraudSettingsMigration())->up();
    $first = DB::table('settings')->orderBy('key')->get(['key', 'value'])->all();
    (require fraudSettingsMigration())->up();

    expect(phase8Stored('fraud'))->toEqual(['pair_tasks' => 5, 'pair_days' => 30])
        ->and(DB::table('settings')->orderBy('key')->get(['key', 'value'])->all())->toEqual($first);
});

it('adds no fraud row to an empty settings table', function () {
    (require fraudSettingsMigration())->up();

    expect(DB::table('settings')->count())->toBe(0);
});
