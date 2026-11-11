<?php

namespace App\Services\Admin;

use App\Enums\AdminAbility;
use App\Enums\AdminAction;
use App\Models\AdminUser;
use App\Models\Setting;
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
    public const EDITABLE = ['fees', 'limits', 'timers', 'fraud', 'app'];

    public const MAX_INTEGER = 1_000_000;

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
            $setting = Setting::query()->whereKey($key)->lockForUpdate()->firstOrFail();

            if (! in_array($key, self::EDITABLE, true)) {
                throw ValidationException::withMessages(['value' => "The {$key} settings are read-only."]);
            }

            $stored = $setting->value;
            $validated = $this->validate($key, $stored, $value);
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
     * @param  array<string, mixed>  $stored
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validate(string $key, array $stored, array $value): array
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

        return $value;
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
            default => ['required', 'integer:strict', 'between:'.(in_array($key, ['timers', 'fraud'], true) ? 1 : 0).",{$max}"],
        };
    }
}
