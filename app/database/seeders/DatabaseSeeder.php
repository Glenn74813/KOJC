<?php

namespace Database\Seeders;

use App\Models\User;
use App\Support\Permissions;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(RolesAndPermissionsSeeder::class);

        $admin = User::firstOrCreate(
            ['email' => 'admin@kojc-ems.test'],
            ['name' => 'Super Admin', 'password' => 'password123', 'status' => 'active', 'email_verified_at' => now()],
        );
        $admin->assignRole(Permissions::SUPER_ADMIN);
    }
}
