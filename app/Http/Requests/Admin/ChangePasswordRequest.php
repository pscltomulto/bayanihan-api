<?php

namespace App\Http\Requests\Admin;

use App\Services\Admin\StaffService;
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
            'password' => ['required', 'string', 'min:'.StaffService::MIN_PASSWORD_LENGTH, 'max:72', 'confirmed', 'different:current_password'],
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
}
