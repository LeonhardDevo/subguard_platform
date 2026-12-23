<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class AdminSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // The admin password comes from the environment only; there is no default in code.
        $password = env('ADMIN_PASSWORD');

        if (! is_string($password) || $password === '') {
            $this->command?->warn(
                'ADMIN_PASSWORD is not set: the admin user was not created or updated. '
                .'Set it in .env and run "php artisan db:seed --class=AdminSeeder".'
            );

            return;
        }

        User::updateOrCreate(
            ['email' => 'admin@subguard.com'],
            [
                'name' => 'System Administrator',
                'password' => Hash::make($password),
                'role' => 'admin',
                'company_name' => 'SubGuard Inc.',
                'is_locked' => false,
                'subscriber_limit' => 999999, // admins have no limit basically
            ]
        );
    }
}
