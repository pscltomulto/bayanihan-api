<?php

namespace Database\Seeders;

use App\Enums\AdminRole;
use App\Models\AdminUser;
use Illuminate\Database\Seeder;

/**
 * The owner admin account from ADMIN_OWNER_* (decision 0001 #6). Skipped
 * unless all three values are set; never duplicated or overwritten.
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

        AdminUser::query()->firstOrCreate(['email' => $email], [
            'name' => $name,
            'password' => $password,
            'role' => AdminRole::Owner,
            'active' => true,
        ]);
    }
}
