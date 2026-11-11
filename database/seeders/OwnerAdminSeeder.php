<?php

namespace Database\Seeders;

use App\Enums\AdminRole;
use App\Models\AdminUser;
use Illuminate\Database\Seeder;

/**
 * The owner admin account from ADMIN_OWNER_* (decision 0001 #6). Skipped
 * unless all three values are set; never duplicated or overwritten. The
 * owner chose this password, so no forced change (decision 0008, 8b #13).
 */
class OwnerAdminSeeder extends Seeder
{
    public function run(): void
    {
        $name = config('bayanihan.owner_admin.name');
        $email = config('bayanihan.owner_admin.email');
        $password = config('bayanihan.owner_admin.password');

        if (blank($name) || blank($email) || blank($password)) {
            $this->command?->warn('Owner admin not seeded: set ADMIN_OWNER_NAME, ADMIN_OWNER_EMAIL and ADMIN_OWNER_PASSWORD.');

            return;
        }

        if (AdminUser::query()->where('email', $email)->exists()) {
            return;
        }

        (new AdminUser)->forceFill([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'role' => AdminRole::Owner,
            'active' => true,
            'password_changed_at' => now(),
        ])->save();
    }
}
