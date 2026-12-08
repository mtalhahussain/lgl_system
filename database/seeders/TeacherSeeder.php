<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class TeacherSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed demo teachers (a pool so each batch can get a different teacher).
     */
    public function run(): void
    {
        $teacherNames = [
            'Muhammad Imran',
            'Abdul Rehman',
            'Yasir Shabbir',
            'Tahir Mehmood',
            'Faisal Zafar',
            'Nadia Parveen',
        ];

        foreach ($teacherNames as $t => $teacherName) {
            User::create([
                'name' => $teacherName,
                'email' => $t === 0 ? 'teacher@lgl.com' : "teacher{$t}@lgl.com",
                'password' => Hash::make('password'),
                'role' => 'teacher',
                'phone' => '+92 123 456 '.(7892 + $t),
                'hourly_rate' => 50.00 + ($t * 5),
                'is_active' => true,
            ]);
        }
    }
}
