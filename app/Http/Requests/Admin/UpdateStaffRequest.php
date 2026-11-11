<?php

namespace App\Http\Requests\Admin;

use App\Enums\AdminRole;
use App\Models\AdminUser;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Either the role or the linked app account (null unlinks), one per request,
 * so each save writes one log.
 */
class UpdateStaffRequest extends StoreStaffRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'role' => ['sometimes', Rule::enum(AdminRole::class)],
            'linked_user' => ['nullable', 'string', Rule::exists('users', 'ulid')->whereNull('deleted_at')],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        /** @var AdminUser $staff */
        $staff = $this->route('staff');

        return [
            function (Validator $validator) use ($staff): void {
                if ($this->has('role') === $this->has('linked_user')) {
                    $validator->errors()->add('role', 'Change either the role or the linked account.');
                }

                $this->linkedElsewhere($validator, $staff);
            },
        ];
    }

    public function changesRole(): bool
    {
        return $this->has('role');
    }
}
