<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AdminAbility;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateSettingRequest;
use App\Models\AdminUser;
use App\Models\Setting;
use App\Services\Admin\AdminGate;
use App\Services\Admin\SettingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The settings page (decision 0008, Q21): every group for owner and admin,
 * editable by the owner only.
 */
class SettingController extends Controller
{
    private const ORDER = ['fees', 'limits', 'timers', 'fraud', 'app', 'location'];

    public function index(Request $request, AdminGate $gate): Response
    {
        $order = array_flip(self::ORDER);
        $settings = Setting::query()
            ->with('updater:id,name')
            ->get()
            ->sortBy(fn (Setting $setting) => $order[$setting->key] ?? PHP_INT_MAX)
            ->values();

        return Inertia::render('Admin/Settings/Index', [
            'settings' => $settings->mapWithKeys(fn (Setting $setting) => [$setting->key => $setting->value])->all(),
            'groups' => $settings->map(fn (Setting $setting) => [
                'key' => $setting->key,
                'editable' => in_array($setting->key, SettingService::EDITABLE, true),
                'updated_at' => $setting->updated_at?->toIso8601ZuluString(),
                'updated_by' => $setting->updater?->name,
            ])->all(),
            'can_edit' => $gate->allows($this->staff($request), AdminAbility::SettingsEdit),
        ]);
    }

    public function update(UpdateSettingRequest $request, string $group, SettingService $service): RedirectResponse
    {
        /** @var array<string, mixed> $value */
        $value = $request->input('value');
        $service->update($this->staff($request), $group, $value, $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', 'Settings saved. They apply from now on; tasks already posted keep their fee.');
    }

    private function staff(Request $request): AdminUser
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');

        return $staff;
    }
}
