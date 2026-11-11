<?php

namespace App\Http\Controllers\Admin\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ChangePasswordRequest;
use App\Models\AdminUser;
use App\Services\Admin\StaffService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PasswordChangeController extends Controller
{
    public function show(Request $request): Response
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');

        return Inertia::render('Admin/Auth/ChangePassword', [
            'required' => $staff->password_changed_at === null,
            'min_length' => StaffService::MIN_PASSWORD_LENGTH,
        ]);
    }

    public function update(ChangePasswordRequest $request, StaffService $service): RedirectResponse
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');
        $version = $service->changePassword($staff, $request->string('password')->toString());
        $request->session()->regenerate();
        $request->session()->put(AdminUser::SESSION_VERSION_KEY, $version);

        return redirect()->route('admin.dashboard')->with('flash.success', 'Password changed.');
    }
}
