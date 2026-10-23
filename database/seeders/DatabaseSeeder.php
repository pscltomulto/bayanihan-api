<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the reference data, the platform user and the owner admin.
     * Every seeder is idempotent, so this can be re-run safely.
     */
    public function run(): void
    {
        $this->call([
            CategorySeeder::class,
            BarangaySeeder::class,
            SettingSeeder::class,
            PlatformUserSeeder::class,
            OwnerAdminSeeder::class,
        ]);
    }
}
