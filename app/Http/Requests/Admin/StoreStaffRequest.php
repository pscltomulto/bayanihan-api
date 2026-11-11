<?php

namespace App\Http\Requests\Admin;

use App\Enums\AdminRole;
use App\Models\AdminUser;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreStaffRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'email' => ['required', 'string', 'email', 'max:191', Rule::unique('admin_users', 'email')],
            'role' => ['required', Rule::enum(AdminRole::class)],
            'linked_user' => ['nullable', 'string', Rule::exists('users', 'ulid')->whereNull('deleted_at')],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->linkedElsewhere($validator, null)];
    }

    public function linkedUser(): ?User
    {
        return $this->filled('linked_user') ? User::query()->where('ulid', $this->string('linked_user')->toString())->firstOrFail() : null;
    }

    /**
     * One app account links to at most one staff member.
     */
    public function linkedElsewhere(Validator $validator, ?AdminUser $staff): void
    {
        if ($validator->errors()->has('linked_user') || ! $this->filled('linked_user')) {
            return;
        }

        $taken = AdminUser::query()
            ->whereIn('linked_user_id', User::query()->select('id')->where('ulid', $this->string('linked_user')->toString()))
            ->when($staff !== null, fn ($query) => $query->whereKeyNot($staff?->id))
            ->exists();

        if ($taken) {
            $validator->errors()->add('linked_user', 'This app account is already linked to a staff member.');
        }
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower(trim($this->input('email')))]);
        }

        if (is_string($this->input('linked_user'))) {
            $this->merge(['linked_user' => Str::lower(trim($this->input('linked_user')))]);
        }
    }
}
