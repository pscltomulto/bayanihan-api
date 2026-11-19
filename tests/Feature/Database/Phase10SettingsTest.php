<?php

use App\Models\Setting;
use App\Support\Settings;
use Database\Seeders\SettingSeeder;
use Illuminate\Support\Facades\DB;

/*
| Phase 10 plan task 1 (Q5, Q9): timers.id_image_purge_days and a new
| retention group, seeded and added to stored rows by one
| *_add_phase_10_settings migration. The migration keeps every stored value,
| adds missing keys, creates the retention row when the table already holds
| settings, and adds no row to an empty table (the seeder fills that one).
*/

const PHASE_10_SETTINGS = [
    'timers' => ['id_image_purge_days' => 90],
    'retention' => ['invalid_webhook_days' => 30, 'webhook_payload_days' => 180],
];

function phase10Stored(string $key): ?array
{
    $value = DB::table('settings')->where('key', $key)->value('value');

    return $value === null ? null : json_decode((string) $value, true);
}

function phase10SettingsMigration(): string
{
    $files = glob(base_path('database/migrations/*_add_phase_10_settings.php')) ?: [];
    expect($files)->toHaveCount(1, 'Expected one *_add_phase_10_settings migration');

    return $files[0];
}

it('seeds a fresh database with every Phase 10 setting at its default', function () {
    (new SettingSeeder)->run();
    Settings::flush();

    foreach (PHASE_10_SETTINGS as $group => $values) {
        foreach ($values as $name => $value) {
            expect(phase10Stored($group)[$name] ?? null)->toBe($value, "{$group}.{$name}")
                ->and(Settings::get("{$group}.{$name}"))->toBe($value);
        }
    }
});

it('adds the Phase 10 keys to stored rows through the seeder and keeps owner values', function () {
    (new Setting)->forceFill(['key' => 'timers', 'value' => ['chat_image_purge_days' => 45, 'id_image_purge_days' => 120]])->save();
    (new Setting)->forceFill(['key' => 'retention', 'value' => ['invalid_webhook_days' => 14]])->save();

    (new SettingSeeder)->run();

    expect(phase10Stored('timers')['chat_image_purge_days'])->toBe(45)
        ->and(phase10Stored('timers')['id_image_purge_days'])->toBe(120)
        ->and(phase10Stored('retention'))->toEqual(['invalid_webhook_days' => 14, 'webhook_payload_days' => 180]);
});

it('upgrades a stored timers row and creates the retention row on migrate, keeping every stored value', function () {
    (new Setting)->forceFill(['key' => 'timers', 'value' => ['dispute_hours' => 48]])->save();
    (new Setting)->forceFill(['key' => 'fees', 'value' => ['min' => 15]])->save();

    (require phase10SettingsMigration())->up();
    Settings::flush();

    expect(phase10Stored('timers'))->toEqual(['dispute_hours' => 48, 'id_image_purge_days' => 90])
        ->and(phase10Stored('retention'))->toEqual(PHASE_10_SETTINGS['retention'])
        ->and(phase10Stored('fees'))->toEqual(['min' => 15])
        ->and(Settings::get('timers.id_image_purge_days'))->toBe(90)
        ->and(Settings::get('retention.webhook_payload_days'))->toBe(180);
});

it('keeps an owner value already stored in the retention row on migrate', function () {
    (new Setting)->forceFill(['key' => 'timers', 'value' => ['id_image_purge_days' => 60]])->save();
    (new Setting)->forceFill(['key' => 'retention', 'value' => ['webhook_payload_days' => 365]])->save();

    (require phase10SettingsMigration())->up();

    expect(phase10Stored('timers'))->toEqual(['id_image_purge_days' => 60])
        ->and(phase10Stored('retention'))->toEqual(['webhook_payload_days' => 365, 'invalid_webhook_days' => 30]);
});

it('changes nothing on a second migrate', function () {
    (new Setting)->forceFill(['key' => 'timers', 'value' => ['id_image_purge_days' => 45]])->save();

    (require phase10SettingsMigration())->up();
    $first = DB::table('settings')->orderBy('key')->get(['key', 'value'])->all();
    (require phase10SettingsMigration())->up();

    expect(phase10Stored('timers')['id_image_purge_days'])->toBe(45)
        ->and(DB::table('settings')->orderBy('key')->get(['key', 'value'])->all())->toEqual($first);
});

it('adds no row to an empty settings table', function () {
    (require phase10SettingsMigration())->up();

    expect(DB::table('settings')->count())->toBe(0);
});
