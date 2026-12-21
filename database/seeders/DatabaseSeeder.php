<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        if (!app()->environment(['local', 'testing'])) {
            throw new \RuntimeException('Demo seeding is allowed only in local or testing environments.');
        }
        // Seed Settings first
        $this->call(SettingsSeeder::class);
        $this->call(BranchSeeder::class); // default NIPA branch
        $this->call(RolePermissionSeeder::class);
        $this->call(CourseSeeder::class);

        // Create Admin User
        User::create([
            'name' => 'System Administrator',
            'email' => 'admin@admin.com',
            'password' => Hash::make('password'),
            'role' => 'admin',
            'phone' => '+92 123 456 7890',
            'is_active' => true,
        ]);

        // Demo data (order matters: batches need admin, teachers, students and courses)
        // $this->call([
        //     TeacherSeeder::class,
        //     StudentSeeder::class,
        //     BatchSeeder::class,
        // ]);

        $this->command?->info('Demo data seeded: Admin accounts');
    }
}
