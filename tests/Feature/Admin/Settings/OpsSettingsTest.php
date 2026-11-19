<?php

use App\Models\AdminUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TrustFixtures as R;

/*
| Phase 10 plan task 1 (Q5, Q9): the owner edits the retention settings on
| the settings page, through SettingService like every other group.
|   timers.id_image_purge_days        90, between 30 and 365
|   retention.invalid_webhook_days    30, between 7 and 365
|   retention.webhook_payload_days   180, between 90 and 730
| retention is an editable group (settings.edit, owner only); a value out of
| range is a validation error keyed value.{name} (422 for a JSON request)
| and writes nothing.
*/

beforeEach(function () {
    R::boot();
    $this->owner = AF::staff('owner');
    AF::confirmPassword();
});

function opsSettingsPut(string $key, array $value, ?AdminUser $staff = null): TestResponse
{
    return AF::send($staff ?? test()->owner, 'PUT', "/admin/settings/{$key}", ['value' => $value, 'reason' => 'Retention review'], '/admin/settings');
}

function opsSettingsStored(string $key): array
{
    return json_decode((string) DB::table('settings')->where('key', $key)->value('value'), true);
}

it('lets the owner set :dataset and logs the change', function (string $group, string $name, int $value) {
    AF::assertFlashSuccess(opsSettingsPut($group, [$name => $value]));

    expect(opsSettingsStored($group)[$name])->toBe($value);
    $log = AF::logs('setting_change')->sole();
    expect($log->after)->toBe(["{$group}.{$name}" => $value])
        ->and($log->admin_user_id)->toBe($this->owner->id);
})->with([
    'the ID image purge at its lowest' => ['timers', 'id_image_purge_days', 30],
    'the ID image purge at its highest' => ['timers', 'id_image_purge_days', 365],
    'invalid webhooks at their lowest' => ['retention', 'invalid_webhook_days', 7],
    'invalid webhooks at their highest' => ['retention', 'invalid_webhook_days', 365],
    'webhook payloads at their lowest' => ['retention', 'webhook_payload_days', 90],
    'webhook payloads at their highest' => ['retention', 'webhook_payload_days', 730],
]);

it('refuses :dataset with an error on the field and writes nothing', function (string $group, string $name, mixed $value) {
    $before = AF::stateWith('settings');

    opsSettingsPut($group, [$name => $value])->assertSessionHasErrors("value.{$name}");

    expect(AF::stateWith('settings'))->toBe($before);
})->with([
    'an ID image purge of 29 days' => ['timers', 'id_image_purge_days', 29],
    'an ID image purge of 366 days' => ['timers', 'id_image_purge_days', 366],
    'an ID image purge of 0 days' => ['timers', 'id_image_purge_days', 0],
    'invalid webhooks kept 6 days' => ['retention', 'invalid_webhook_days', 6],
    'invalid webhooks kept 366 days' => ['retention', 'invalid_webhook_days', 366],
    'webhook payloads kept 89 days' => ['retention', 'webhook_payload_days', 89],
    'webhook payloads kept 731 days' => ['retention', 'webhook_payload_days', 731],
    'webhook payloads as text' => ['retention', 'webhook_payload_days', '180'],
    'an unknown retention name' => ['retention', 'chat_days', 30],
]);

it('answers a JSON request with an out-of-range value with 422 on the field', function () {
    AF::actingAs($this->owner);
    $before = AF::stateWith('settings');

    $this->putJson('/admin/settings/retention', ['value' => ['invalid_webhook_days' => 400], 'reason' => 'Retention review'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('value.invalid_webhook_days');

    expect(AF::stateWith('settings'))->toBe($before);
});

it('shows the retention group with its defaults on the settings page', function () {
    $props = AF::props(AF::get($this->owner, '/admin/settings'));

    expect($props['settings'])->toHaveKey('retention')
        ->and($props['settings']['retention'])->toEqual(['invalid_webhook_days' => 30, 'webhook_payload_days' => 180])
        ->and($props['settings']['timers']['id_image_purge_days'])->toBe(90);
});

it('refuses an admin and a moderator the retention edit with 403', function (string $role) {
    $before = AF::stateWith('settings');

    AF::assertForbidden(opsSettingsPut('retention', ['invalid_webhook_days' => 60], AF::staff($role)));

    expect(AF::stateWith('settings'))->toBe($before);
})->with(['admin', 'moderator']);
