<?php

namespace App\Http\Controllers\Admin\Auth;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The sign-in pages. Fortify handles their form posts (config/fortify.php,
 * views off); the challenge page needs a password step in this session.
 */
class AuthPageController extends Controller
{
    public function login(): Response
    {
        return Inertia::render('Admin/Auth/Login');
    }

    public function challenge(Request $request): Response|RedirectResponse
    {
        $id = $request->session()->get('login.id');

        if ($id === null || AdminUser::query()->whereKey($id)->doesntExist()) {
            return redirect()->route('admin.login');
        }

        return Inertia::render('Admin/Auth/TwoFactorChallenge');
    }

    public function confirmPassword(): Response
    {
        return Inertia::render('Admin/Auth/ConfirmPassword');
    }
}
