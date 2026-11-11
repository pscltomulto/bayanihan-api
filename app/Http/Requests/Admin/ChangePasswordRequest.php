<?php

namespace App\Http\Requests\Admin;

use App\Models\AdminUser;
use App\Services\Admin\StaffService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class ChangePasswordRequest extends FormRequest
{
    /**
     * bcrypt reads only the first 72 bytes, so a longer password would not be what it seems.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'current_password:admin'],
            'password' => ['required', 'string', 'min:'.StaffService::MIN_PASSWORD_LENGTH, 'max:72', 'confirmed', 'different:current_password', $this->notEmail(...)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'password.different' => 'Choose a new password, not the one you signed in with.',
        ];
    }

    private function notEmail(string $attribute, mixed $value, Closure $fail): void
    {
        /** @var AdminUser $staff */
        $staff = $this->user('admin');

        if (is_string($value) && strcasecmp(trim($value), $staff->email) === 0) {
            $fail('Choose a password that is not your e-mail address.');
        }
    }
}
