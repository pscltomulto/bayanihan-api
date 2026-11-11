<?php

use App\Models\AdminUser;
use App\Support\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;

/*
| Plan task 14, Q21, D1, D10: the settings page.
|
| Contract assumed:
|   GET /admin/settings        Admin/Settings/Index (ability settings.view: owner, admin);
|                              props.settings = {group: {key: value}} for fees, limits, timers,
|                              location, app; props.can_edit (owner only); the last change of a
|                              group names the staff member who made it.
|   PUT /admin/settings/{key}  {value: {name: new value, …}, reason} (ability settings.edit:
|                              owner). value holds the names to change; names not sent keep
|                              their value. Editable groups: fees, limits, timers, app; location
|                              is read-only (a validation error); an unknown group → 404.
|                              Validation errors are keyed value.{name}: integers ≥ 0 everywhere,
|                              fees.rate_percent 0..20, timers.* ≥ 1, app.min_app_version
|                              MAJOR.MINOR.PATCH, app.maintenance_mode boolean, unknown names
|                              refused.
|   One log setting_change (subject_type setting): before/after hold only the names that
|   changed, keyed "{group}.{name}"; settings.updated_by = the owner.
| Fee changes apply to new tasks only: a task keeps the fee stored at posting.
*/

beforeEach(function () {
    R::boot();
    $this->owner = AF::staff('owner');
    AF::confirmPassword();
});

/**
 * @param  array<string, mixed>  $value
 */
function settingsPut(?AdminUser $staff, string $key, array $value, ?string $reason = 'Pilot pricing review'): TestResponse
{
    return AF::send($staff, 'PUT', "/admin/settings/{$key}", array_filter(['value' => $value, 'reason' => $reason], fn ($v) => $v !== null), '/admin/settings');
}

function settingsStored(string $key): array
{
    return json_decode((string) DB::table('settings')->where('key', $key)->value('value'), true);
}

function settingsState(): array
{
    return AF::stateWith('settings');
}

it('lets the owner raise fees.min from 10 to 15, logging only the changed name', function () {
    $before = settingsStored('fees');

    AF::assertFlashSuccess(settingsPut($this->owner, 'fees', ['min' => 15, 'rate_percent' => 5]));

    expect(settingsStored('fees'))->toEqual(['min' => 15] + $before)
        ->and((int) DB::table('settings')->where('key', 'fees')->value('updated_by'))->toBe($this->owner->id);
    $log = AF::logs('setting_change')->sole();
    expect($log->admin_user_id)->toBe($this->owner->id)
        ->and($log->role->value)->toBe('owner')
        ->and($log->subject_type)->toBe('setting')
        ->and($log->before)->toBe(['fees.min' => 10])
        ->and($log->after)->toBe(['fees.min' => 15])
        ->and($log->reason)->toBe('Pilot pricing review')
        ->and(AF::writes())->toBe(1);
});

it('charges the new minimum on new tasks and keeps the stored fee on existing ones', function () {
    $poster = T::poster(2000);
    $worker = A::worker();
    $existing = T::lockedTask($poster, 100);
    DB::table('tasks')->where('id', $existing->id)->update(['worker_id' => $worker->id, 'status' => 'proof_submitted', 'applications_open' => false]);

    AF::assertFlashSuccess(settingsPut($this->owner, 'fees', ['min' => 15]));

    $created = T::post($poster, T::payload(['points' => 100]))->assertCreated();
    expect($created->json('data.fee'))->toBe(max(intdiv(100 * 5, 100), 15))
        ->and($existing->fresh()->fee)->toBe(max(intdiv(100 * 5, 100), 10));

    WF::service()->releaseToWorker($existing->fresh());
    expect(WF::wallet($worker)->available)->toBe(100 - 10);
});

it('sees the change at once in this process and tells other processes to reload', function () {
    expect(Settings::get('fees.min'))->toBe(10);
    $stamp = Cache::get(Settings::VERSION_KEY);

    AF::assertFlashSuccess(settingsPut($this->owner, 'fees', ['min' => 15]));

    expect(Settings::get('fees.min'))->toBe(15)
        ->and(Cache::get(Settings::VERSION_KEY))->not->toBeNull()->not->toBe($stamp);

    Settings::revalidate();
    expect(Settings::get('fees.min'))->toBe(15);
});

it('accepts the edges of the allowed ranges (:dataset)', function (string $key, array $value) {
    AF::assertFlashSuccess(settingsPut($this->owner, $key, $value));

    expect(array_intersect_key(settingsStored($key), $value))->toBe($value);
})->with([
    'rate 0' => ['fees', ['rate_percent' => 0]],
    'rate 20' => ['fees', ['rate_percent' => 20]],
    'a limit of 0' => ['limits', ['max_reopens' => 0]],
    'a timer of 1' => ['timers', ['dispute_response_hours' => 1]],
    'a semver version' => ['app', ['min_app_version' => '2.10.3']],
    'maintenance on' => ['app', ['maintenance_mode' => true]],
]);

it('refuses an invalid value with a validation error and writes nothing (:dataset)', function (string $key, array $value, string $field) {
    $before = settingsState();

    settingsPut($this->owner, $key, $value)->assertSessionHasErrors($field);

    expect(settingsState())->toBe($before);
})->with([
    'rate over 20' => ['fees', ['rate_percent' => 21], 'value.rate_percent'],
    'negative rate' => ['fees', ['rate_percent' => -1], 'value.rate_percent'],
    'negative minimum' => ['fees', ['min' => -1], 'value.min'],
    'minimum as text' => ['fees', ['min' => 'ten'], 'value.min'],
    'minimum with decimals' => ['fees', ['min' => 2.5], 'value.min'],
    'negative limit' => ['limits', ['task_min' => -5], 'value.task_min'],
    'timer of 0' => ['timers', ['dispute_hours' => 0], 'value.dispute_hours'],
    'version without patch' => ['app', ['min_app_version' => '1.2'], 'value.min_app_version'],
    'version with a v' => ['app', ['min_app_version' => 'v1.2.0'], 'value.min_app_version'],
    'maintenance as text' => ['app', ['maintenance_mode' => 'yes'], 'value.maintenance_mode'],
    'unknown name' => ['fees', ['surge_percent' => 3], 'value.surge_percent'],
]);

it('keeps location read-only: changing approx_offset_max_m is refused (:dataset)', function (int $meters) {
    $before = settingsState();

    settingsPut($this->owner, 'location', ['approx_offset_max_m' => $meters])->assertSessionHasErrors();

    expect(settingsState())->toBe($before)
        ->and(settingsStored('location')['approx_offset_max_m'])->toBe(300);
})->with(['shrink' => 200, 'grow' => 400]);

it('answers 404 for an unknown settings group', function () {
    AF::assertFlashSuccess(settingsPut($this->owner, 'timers', ['dispute_hours' => 48]));
    $before = settingsState();

    settingsPut($this->owner, 'payments', ['live' => true])->assertNotFound();

    expect(settingsState())->toBe($before);
});

it('needs a reason', function () {
    $before = settingsState();

    settingsPut($this->owner, 'fees', ['min' => 15], null)->assertSessionHasErrors('reason');

    expect(settingsState())->toBe($before);
});

it('shows an admin the settings read-only and refuses their edit with 403', function () {
    $admin = AF::staff('admin');
    $before = settingsState();

    $page = AF::get($admin, '/admin/settings');
    AF::assertPage($page, 'Admin/Settings/Index');
    expect(AF::props($page)['can_edit'])->toBeFalse()
        ->and(AF::props($page)['settings']['fees']['min'])->toBe(10);

    AF::assertForbidden(settingsPut($admin, 'fees', ['min' => 15]));
    expect(settingsState())->toBe($before);
});

it('shows the owner every group, editable', function () {
    $props = AF::props(AF::get($this->owner, '/admin/settings'));

    expect($props['can_edit'])->toBeTrue()
        ->and(array_keys($props['settings']))->toContain('fees', 'limits', 'timers', 'location', 'app')
        ->and($props['settings']['fees']['rate_percent'])->toBe(5)
        ->and($props['settings']['limits']['adjustment_approval_over'])->toBe(1000);
});

it('names who made the last change of a group on the page', function () {
    AF::assertFlashSuccess(settingsPut($this->owner, 'timers', ['dispute_hours' => 48]));

    expect(AF::propsJson(AF::get(AF::staff('admin'), '/admin/settings')))->toContain($this->owner->name);
});

it('refuses a moderator the page and the edit with 403', function () {
    $moderator = AF::staff('moderator');
    $before = settingsState();

    AF::assertForbidden(AF::get($moderator, '/admin/settings'));
    AF::assertForbidden(settingsPut($moderator, 'fees', ['min' => 15]));

    expect(settingsState())->toBe($before);
});

it('rolls back the change and the log when the request fails after the log write', function () {
    $before = settingsState();
    AF::failAfterLog();

    settingsPut($this->owner, 'fees', ['min' => 15])->assertStatus(500);

    expect(settingsState())->toBe($before);
    Settings::flush();
    expect(Settings::get('fees.min'))->toBe(10);
});

it('writes nothing for an owner without 2FA or an inactive one', function () {
    $before = settingsState();

    AF::assertRedirectsToSetup(settingsPut(AF::staff('owner', twoFactor: false), 'fees', ['min' => 15]));
    AF::assertRedirectsToLogin(settingsPut(AF::staff('owner', active: false), 'fees', ['min' => 15]));

    expect(settingsState())->toBe($before);
});

/*
| Fix round 1 (8b) E7: lower bounds where 0 is meaningless, and the ordering
| between related names, checked after merging the sent names with the
| stored ones. Errors are keyed value.{name} on the name that was sent.
*/

it('refuses 0 where it would switch a feature off (:dataset)', function (string $group, string $name) {
    $before = AF::stateWith('settings');

    settingsPut($this->owner, $group, [$name => 0])->assertSessionHasErrors("value.{$name}");

    expect(AF::stateWith('settings'))->toBe($before);
})->with([
    ['limits', 'task_min'], ['limits', 'tier1_max_task'], ['limits', 'max_applicants'], ['limits', 'max_shortlist'],
    ['limits', 'max_open_tasks_per_user'], ['limits', 'otp_per_phone_hour'], ['limits', 'otp_global_day'],
    ['limits', 'max_proof_photos'], ['limits', 'report_hide_count'], ['limits', 'task_deadline_max_days'],
    ['fees', 'cash_out_min'], ['fees', 'cash_in_min'], ['fees', 'cash_outs_per_day'],
]);

it('still accepts 0 where it means none (:dataset)', function (string $group, string $name) {
    AF::assertFlashSuccess(settingsPut($this->owner, $group, [$name => 0]));
})->with([['fees', 'min'], ['fees', 'cash_out_fee'], ['limits', 'max_reopens'], ['limits', 'adjustment_approval_over']]);

it('refuses a value out of order with the stored ones (:dataset)', function (string $group, array $value, string $error) {
    $before = AF::stateWith('settings');

    settingsPut($this->owner, $group, $value)->assertSessionHasErrors("value.{$error}");

    expect(AF::stateWith('settings'))->toBe($before);
})->with([
    'task_min above tier 1' => ['limits', ['task_min' => 1001], 'task_min'],
    'tier 1 above tier 2' => ['limits', ['tier1_max_task' => 6000], 'tier1_max_task'],
    'tier 2 below tier 1' => ['limits', ['tier2_max_task' => 999], 'tier2_max_task'],
    'tier 1 below task_min' => ['limits', ['tier1_max_task' => 49], 'tier1_max_task'],
    'shortlist above applicants' => ['limits', ['max_shortlist' => 16], 'max_shortlist'],
    'applicants below shortlist' => ['limits', ['max_applicants' => 4], 'max_applicants'],
    'OTP hour above day' => ['limits', ['otp_global_hour' => 2001], 'otp_global_hour'],
    'deadline minimum beyond the maximum' => ['limits', ['task_deadline_min_minutes' => 30 * 1440 + 1], 'task_deadline_min_minutes'],
    'cash-out fee at the minimum' => ['fees', ['cash_out_fee' => 100], 'cash_out_fee'],
    'cash-out minimum at the fee' => ['fees', ['cash_out_min' => 15], 'cash_out_min'],
    'warning at auto-release' => ['timers', ['auto_release_warning_hours' => 24], 'auto_release_warning_hours'],
    'no-start minimum above no-start' => ['timers', ['no_start_min_hours' => 49], 'no_start_min_hours'],
    'response after the decision time' => ['timers', ['dispute_response_hours' => 73], 'dispute_response_hours'],
]);

it('accepts names changed together that are in order only together', function () {
    AF::assertFlashSuccess(settingsPut($this->owner, 'limits', ['tier1_max_task' => 6000, 'tier2_max_task' => 8000]));

    expect(DB::table('settings')->where('key', 'limits')->value('value'))->toContain('"tier2_max_task": 8000');
});

it('accepts equal values where the order is not strict', function () {
    AF::assertFlashSuccess(settingsPut($this->owner, 'limits', ['max_shortlist' => 15]));
});

it('skips an order check whose other name is missing from the stored group (:dataset)', function (string $group, string $missing, array $value) {
    $stored = settingsStored($group);
    unset($stored[$missing]);
    DB::table('settings')->where('key', $group)->update(['value' => json_encode($stored)]);
    Settings::flush();

    AF::assertFlashSuccess(settingsPut($this->owner, $group, $value));

    expect(settingsStored($group))->toEqual($value + $stored);
})->with([
    'timers pair' => ['timers', 'auto_release_warning_hours', ['auto_release_hours' => 48]],
    'limits deadline window' => ['limits', 'task_deadline_max_days', ['task_deadline_min_minutes' => 60]],
]);
