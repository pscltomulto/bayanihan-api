<?php

namespace App\Http\Controllers\Admin\Auth;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Fortify;

/**
 * First-time 2FA enrolment (decision 0008, Q3): confirm the password, turn
 * 2FA on, scan the QR code, confirm a code, then see the recovery codes once.
 * The secret is sent only while it is not yet confirmed.
 */
class TwoFactorSetupController extends Controller
{
    public function __invoke(Request $request): Response
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');
        $confirmedAt = $request->session()->get('auth.password_confirmed_at');
        $pending = $staff->two_factor_secret !== null && ! $staff->hasConfirmedTwoFactor();
        $justConfirmed = $staff->hasConfirmedTwoFactor() && $request->session()->get('status') === Fortify::TWO_FACTOR_AUTHENTICATION_CONFIRMED;

        return Inertia::render('Admin/Auth/TwoFactorSetup', [
            'password_confirmed' => is_int($confirmedAt) && now()->getTimestamp() - $confirmedAt < (int) config('auth.password_timeout'),
            'enabled' => $staff->two_factor_secret !== null,
            'confirmed' => $staff->hasConfirmedTwoFactor(),
            'qr_code' => $pending ? 'data:image/svg+xml;base64,'.base64_encode($staff->twoFactorQrCodeSvg()) : null,
            'setup_key' => $pending ? Fortify::currentEncrypter()->decrypt($staff->two_factor_secret) : null,
            'recovery_codes' => $justConfirmed ? $staff->recoveryCodes() : null,
        ]);
    }
}
