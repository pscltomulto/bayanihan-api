<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AdminRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StaffReasonRequest;
use App\Http\Requests\Admin\StoreStaffRequest;
use App\Http\Requests\Admin\UpdateStaffRequest;
use App\Http\Resources\Admin\StaffMemberResource;
use App\Models\AdminUser;
use App\Services\Admin\StaffService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Staff accounts (owner only). A temporary password travels to the next page
 * once, encrypted in the session flash (HandleAdminInertiaRequests decrypts it).
 */
class StaffController extends Controller
{
    public function index(Request $request): Response
    {
        $staff = AdminUser::query()->with('linkedUser')->orderByDesc('active')->orderBy('name')->get();

        return Inertia::render('Admin/Staff/Index', [
            'staff' => StaffMemberResource::collection($staff)->resolve($request),
            'roles' => array_map(fn (AdminRole $role) => $role->value, AdminRole::cases()),
        ]);
    }

    public function show(Request $request, AdminUser $staff): Response
    {
        return Inertia::render('Admin/Staff/Edit', [
            'member' => StaffMemberResource::make($staff->load('linkedUser'))->resolve($request),
            'roles' => array_map(fn (AdminRole $role) => $role->value, AdminRole::cases()),
        ]);
    }

    public function store(StoreStaffRequest $request, StaffService $service): RedirectResponse
    {
        [$staff, $password] = $service->create(
            $this->owner($request),
            $request->string('name')->toString(),
            $request->string('email')->toString(),
            AdminRole::from($request->string('role')->toString()),
            $request->linkedUser(),
            $request->string('reason')->toString(),
        );

        return redirect()->route('admin.staff.show', $staff)
            ->with('flash.success', "{$staff->name} can sign in now. Give them the temporary password below; it is shown only this once.")
            ->with('flash.temporary_password', Crypt::encryptString($password));
    }

    public function update(UpdateStaffRequest $request, AdminUser $staff, StaffService $service): RedirectResponse
    {
        $reason = $request->string('reason')->toString();

        if ($request->changesRole()) {
            $service->changeRole($this->owner($request), $staff, AdminRole::from($request->string('role')->toString()), $reason);

            return redirect()->back()->with('flash.success', 'Role changed. It applies from their next request.');
        }

        $service->link($this->owner($request), $staff, $request->linkedUser(), $reason);

        return redirect()->back()->with('flash.success', 'Linked app account saved.');
    }

    public function deactivate(StaffReasonRequest $request, AdminUser $staff, StaffService $service): RedirectResponse
    {
        $service->deactivate($this->owner($request), $staff, $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', "{$staff->name} is deactivated and signed out.");
    }

    public function reactivate(StaffReasonRequest $request, AdminUser $staff, StaffService $service): RedirectResponse
    {
        $service->reactivate($this->owner($request), $staff, $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', "{$staff->name} can sign in again.");
    }

    public function resetTwoFactor(StaffReasonRequest $request, AdminUser $staff, StaffService $service): RedirectResponse
    {
        $service->resetTwoFactor($this->owner($request), $staff, $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', "{$staff->name} is signed out and sets up two-factor authentication again after signing in again.");
    }

    public function resetPassword(StaffReasonRequest $request, AdminUser $staff, StaffService $service): RedirectResponse
    {
        $password = $service->resetPassword($this->owner($request), $staff, $request->string('reason')->toString());

        return redirect()->route('admin.staff.show', $staff)
            ->with('flash.success', "Give {$staff->name} the temporary password below; it is shown only this once and must be changed at their next sign-in.")
            ->with('flash.temporary_password', Crypt::encryptString($password));
    }

    private function owner(Request $request): AdminUser
    {
        /** @var AdminUser $owner */
        $owner = $request->user('admin');

        return $owner;
    }
}
