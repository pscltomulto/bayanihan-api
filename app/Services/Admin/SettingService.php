<?php

namespace App\Services\Admin;

use App\Enums\AdminAbility;
use App\Enums\AdminAction;
use App\Models\AdminUser;
use App\Models\Setting;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The owner's settings edits (decision 0008, Q21). Only the names sent change;
 * the rest of the group keeps its stored value. Location is read-only: the
 * approximate circles already drawn depend on today's offsets (0004 L3).
 * Fee changes reach new tasks only, since a task stores its fee at posting.
 */
class SettingService
{
    public const EDITABLE = ['fees', 'limits', 'timers', 'fraud', 'app', 'retention'];

    public const MAX_INTEGER = 1_000_000;

    /** Names where 0 would switch the feature off by accident (no tasks, no sign-ins, no proof). */
    private const AT_LEAST_ONE = [
        'fees.cash_out_min', 'fees.cash_in_min', 'fees.cash_outs_per_day',
        'limits.tier1_max_task', 'limits.tier2_max_task', 'limits.task_min', 'limits.max_applicants', 'limits.max_shortlist',
        'limits.max_open_tasks_per_user', 'limits.otp_per_phone_hour', 'limits.otp_per_device_hour', 'limits.otp_per_ip_hour',
        'limits.otp_verify_per_phone_hour', 'limits.otp_verify_per_ip_hour', 'limits.otp_verify_fail_per_phone_day',
        'limits.otp_global_hour', 'limits.otp_global_day', 'limits.task_deadline_min_minutes', 'limits.task_deadline_max_days',
        'limits.max_proof_photos', 'limits.report_hide_count',
        'limits.cash_in_max', 'limits.cash_in_daily_max', 'limits.max_pending_cash_ins', 'limits.cash_out_max', 'limits.max_payout_accounts',
    ];

    /**
     * Within a group, after merging with the stored values: [lower, higher, lower must be strictly less].
     *
     * @var array<string, list<array{0: string, 1: string, 2: bool}>>
     */
    private const ORDERED = [
        'fees' => [['cash_out_fee', 'cash_out_min', true]],
        'limits' => [
            ['task_min', 'tier1_max_task', false],
            ['tier1_max_task', 'tier2_max_task', false],
            ['max_shortlist', 'max_applicants', false],
            ['otp_global_hour', 'otp_global_day', false],
            ['cash_in_max', 'cash_in_daily_max', false],
        ],
        'timers' => [
            ['auto_release_warning_hours', 'auto_release_hours', true],
            ['no_start_min_hours', 'no_start_hours', false],
            ['dispute_response_hours', 'dispute_hours', false],
        ],
    ];

    /**
     * Across groups, lower at most higher; saving either group locks both rows.
     *
     * @var list<array{0: string, 1: string}>
     */
    private const ORDERED_ACROSS = [
        ['fees.cash_in_min', 'limits.cash_in_max'],
        ['fees.cash_out_min', 'limits.cash_out_max'],
    ];

    public function __construct(
        private readonly AdminGate $gate,
        private readonly AdminLogger $logger,
    ) {}

    /**
     * @param  array<string, mixed>  $value
     *
     * @throws ValidationException
     */
    public function update(AdminUser $staff, string $key, array $value, string $reason): Setting
    {
        return DB::transaction(function () use ($staff, $key, $value, $reason): Setting {
            $this->gate->authorize($staff, AdminAbility::SettingsEdit);
            $locked = Setting::query()->whereIn('key', $this->groupsLockedWith($key))->orderBy('key')->lockForUpdate()->get()->keyBy('key');
            $setting = $locked->get($key) ?? throw (new ModelNotFoundException)->setModel(Setting::class, [$key]);

            if (! in_array($key, self::EDITABLE, true)) {
                throw ValidationException::withMessages(['value' => "The {$key} settings are read-only."]);
            }

            $stored = $setting->value;
            $others = $locked->toBase()->except($key)->map(fn (Setting $other) => $other->value)->all();
            $validated = $this->validate($key, $stored, $value, $others);
            $before = [];
            $after = [];

            foreach ($validated as $name => $new) {
                if (($stored[$name] ?? null) !== $new) {
                    $before["{$key}.{$name}"] = $stored[$name] ?? null;
                    $after["{$key}.{$name}"] = $new;
                }
            }

            if ($after === []) {
                return $setting;
            }

            $setting->forceFill(['value' => $validated + $stored, 'updated_by' => $staff->id])->save();
            $this->logger->write($staff, AdminAction::SettingChange, $setting, $reason, $before, $after);

            return $setting;
        }, 3);
    }

    /**
     * @return list<string>
     */
    private function groupsLockedWith(string $key): array
    {
        $groups = [$key];

        foreach (self::ORDERED_ACROSS as $pair) {
            $pairGroups = array_map(fn (string $name) => strstr($name, '.', true), $pair);

            if (in_array($key, $pairGroups, true)) {
                $groups = [...$groups, ...$pairGroups];
            }
        }

        return array_values(array_unique($groups));
    }

    /**
     * @param  array<string, mixed>  $stored
     * @param  array<string, mixed>  $value
     * @param  array<string, array<string, mixed>>  $others
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validate(string $key, array $stored, array $value, array $others): array
    {
        $unknown = array_diff_key($value, $stored);

        if ($unknown !== []) {
            throw ValidationException::withMessages(
                collect(array_keys($unknown))->mapWithKeys(fn (int|string $name) => ["value.{$name}" => "There is no {$key}.{$name} setting."])->all(),
            );
        }

        $rules = ['value' => ['required', 'array']];

        foreach (array_keys($value) as $name) {
            $rules["value.{$name}"] = $this->rules($key, (string) $name);
        }

        Validator::make(['value' => $value], $rules)->validate();
        $this->assertConsistent($key, $value + $stored, $value, $others);

        return $value;
    }

    /**
     * A pair with a name missing from the stored group (a group seeded before
     * that name existed) is skipped rather than failing the save.
     *
     * @param  array<string, mixed>  $merged
     * @param  array<string, mixed>  $sent
     * @param  array<string, array<string, mixed>>  $others
     *
     * @throws ValidationException
     */
    private function assertConsistent(string $key, array $merged, array $sent, array $others): void
    {
        $groups = [$key => $merged] + $others;
        $errors = [];

        foreach (self::ORDERED[$key] ?? [] as [$lower, $higher, $strict]) {
            if (! array_key_exists($lower, $merged) || ! array_key_exists($higher, $merged)) {
                continue;
            }

            $ok = $strict ? $merged[$lower] < $merged[$higher] : $merged[$lower] <= $merged[$higher];

            if (! $ok) {
                $name = array_key_exists($lower, $sent) ? $lower : $higher;
                $errors["value.{$name}"] = "{$key}.{$lower} ({$merged[$lower]}) must be ".($strict ? 'less than' : 'at most')." {$key}.{$higher} ({$merged[$higher]}).";
            }
        }

        foreach (self::ORDERED_ACROSS as [$lower, $higher]) {
            [$lowerGroup, $lowerName] = explode('.', $lower, 2);
            [$higherGroup, $higherName] = explode('.', $higher, 2);
            $own = $lowerGroup === $key ? $lowerName : ($higherGroup === $key ? $higherName : null);

            if ($own === null || ! array_key_exists($lowerName, $groups[$lowerGroup] ?? []) || ! array_key_exists($higherName, $groups[$higherGroup] ?? [])) {
                continue;
            }

            if ($groups[$lowerGroup][$lowerName] > $groups[$higherGroup][$higherName]) {
                $errors["value.{$own}"] = "{$lower} ({$groups[$lowerGroup][$lowerName]}) must be at most {$higher} ({$groups[$higherGroup][$higherName]}).";
            }
        }

        if ($key === 'limits' && array_key_exists('task_deadline_min_minutes', $merged) && array_key_exists('task_deadline_max_days', $merged)
            && $merged['task_deadline_min_minutes'] > $merged['task_deadline_max_days'] * 1440) {
            $name = array_key_exists('task_deadline_min_minutes', $sent) ? 'task_deadline_min_minutes' : 'task_deadline_max_days';
            $errors["value.{$name}"] = 'limits.task_deadline_min_minutes must fit within limits.task_deadline_max_days.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @return list<string>
     */
    private function rules(string $key, string $name): array
    {
        $max = self::MAX_INTEGER;

        return match ("{$key}.{$name}") {
            'app.min_app_version' => ['required', 'string', 'max:20', 'regex:/\A(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)\z/'],
            'app.maintenance_mode' => ['required', 'boolean:strict'],
            'fees.rate_percent' => ['required', 'integer:strict', 'between:0,20'],
            'fraud.pair_tasks' => ['required', 'integer:strict', "between:2,{$max}"],
            'timers.id_image_purge_days' => ['required', 'integer:strict', 'between:30,365'],
            'retention.invalid_webhook_days' => ['required', 'integer:strict', 'between:7,365'],
            'retention.webhook_payload_days' => ['required', 'integer:strict', 'between:90,730'],
            default => ['required', 'integer:strict', 'between:'.(in_array($key, ['timers', 'fraud'], true) || in_array("{$key}.{$name}", self::AT_LEAST_ONE, true) ? 1 : 0).",{$max}"],
        };
    }
}
