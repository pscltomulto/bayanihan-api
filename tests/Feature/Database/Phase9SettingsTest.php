<?php

use App\Models\Setting;
use App\Support\Settings;
use Database\Seeders\SettingSeeder;
use Illuminate\Support\Facades\DB;

/*
| Plan task 1 (Q4, Q6, Q8, Q9, Q7): the ten Phase 9 settings, seeded and added
| to stored rows by one *_add_phase_9_settings migration, which keeps every
| stored value, adds missing keys and adds no row to an empty table (the
| seeder fills that one).
*/

const PHASE_9_SETTINGS = [
    'limits' => ['cash_in_max' => 10000, 'cash_in_daily_max' => 20000, 'max_pending_cash_ins' => 3, 'cash_out_max' => 10000, 'max_payout_accounts' => 3, 'payout_max_retries' => 3],
    'timers' => ['cash_in_expiry_minutes' => 60, 'payout_account_cooldown_hours' => 24, 'failed_payout_refund_hours' => 24],
    'fraud' => ['fast_cash_out_hours' => 24],
];

function phase9Stored(string $key): array
{
    return json_decode((string) DB::table('settings')->where('key', $key)->value('value'), true);
}

function phase9SettingsMigration(): string
{
    $files = glob(base_path('database/migrations/*_add_phase_9_settings.php')) ?: [];
    expect($files)->toHaveCount(1, 'Expected one *_add_phase_9_settings migration');

    return $files[0];
}

it('seeds a fresh database with every Phase 9 setting at its default', function () {
    (new SettingSeeder)->run();
    Settings::flush();

    foreach (PHASE_9_SETTINGS as $group => $values) {
        foreach ($values as $name => $value) {
            expect(phase9Stored($group)[$name] ?? null)->toBe($value, "{$group}.{$name}")
                ->and(Settings::get("{$group}.{$name}"))->toBe($value);
        }
    }
});

it('adds the Phase 9 keys to stored rows through the seeder and keeps owner values', function () {
    (new Setting)->forceFill(['key' => 'limits', 'value' => ['cash_in_max' => 5000, 'task_min' => 60]])->save();
    (new Setting)->forceFill(['key' => 'timers', 'value' => ['payout_account_cooldown_hours' => 48]])->save();
    (new Setting)->forceFill(['key' => 'fraud', 'value' => ['pair_tasks' => 4]])->save();

    (new SettingSeeder)->run();

    expect(phase9Stored('limits')['cash_in_max'])->toBe(5000)
        ->and(phase9Stored('limits')['task_min'])->toBe(60)
        ->and(phase9Stored('limits')['cash_in_daily_max'] ?? null)->toBe(20000)
        ->and(phase9Stored('timers')['payout_account_cooldown_hours'])->toBe(48)
        ->and(phase9Stored('timers')['failed_payout_refund_hours'] ?? null)->toBe(24)
        ->and(phase9Stored('fraud')['pair_tasks'])->toBe(4)
        ->and(phase9Stored('fraud')['fast_cash_out_hours'] ?? null)->toBe(24);
});

it('upgrades existing limits, timers and fraud rows on migrate, keeping every stored value', function () {
    (new Setting)->forceFill(['key' => 'limits', 'value' => ['report_hide_count' => 4, 'cash_out_max' => 8000]])->save();
    (new Setting)->forceFill(['key' => 'timers', 'value' => ['dispute_hours' => 48]])->save();
    (new Setting)->forceFill(['key' => 'fraud', 'value' => ['pair_tasks' => 3, 'pair_days' => 30]])->save();

    (require phase9SettingsMigration())->up();
    Settings::flush();

    expect(phase9Stored('limits'))->toEqual(['report_hide_count' => 4] + ['cash_out_max' => 8000] + PHASE_9_SETTINGS['limits'])
        ->and(phase9Stored('timers'))->toEqual(['dispute_hours' => 48] + PHASE_9_SETTINGS['timers'])
        ->and(phase9Stored('fraud'))->toEqual(['pair_tasks' => 3, 'pair_days' => 30, 'fast_cash_out_hours' => 24])
        ->and(Settings::get('limits.cash_out_max'))->toBe(8000)
        ->and(Settings::get('timers.cash_in_expiry_minutes'))->toBe(60);
});

it('changes nothing on a second migrate', function () {
    (new Setting)->forceFill(['key' => 'limits', 'value' => ['max_payout_accounts' => 2]])->save();
    (new Setting)->forceFill(['key' => 'timers', 'value' => []])->save();
    (new Setting)->forceFill(['key' => 'fraud', 'value' => []])->save();

    (require phase9SettingsMigration())->up();
    $first = DB::table('settings')->orderBy('key')->get(['key', 'value'])->all();
    (require phase9SettingsMigration())->up();

    expect(phase9Stored('limits')['max_payout_accounts'])->toBe(2)
        ->and(DB::table('settings')->orderBy('key')->get(['key', 'value'])->all())->toEqual($first);
});

it('adds no row to an empty settings table', function () {
    (require phase9SettingsMigration())->up();

    expect(DB::table('settings')->count())->toBe(0);
});
