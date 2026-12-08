<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class StudentSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed demo students.
     */
    public function run(): void
    {
        $studentNames = [
            'Muhammad Ali', 'Ahmed Raza', 'Bilal Khan', 'Usman Ghani', 'Hamza Tariq',
            'Abdullah Yousuf', 'Zain Malik', 'Hassan Iqbal', 'Omar Farooq', 'Saad Hussain',
            'Ayesha Siddiqui', 'Fatima Noor', 'Maryam Shahid', 'Khadija Aslam', 'Zainab Riaz',
            'Amna Javed', 'Hira Saleem', 'Sana Rashid', 'Aisha Kamran', 'Rabia Nawaz',
        ];

        foreach ($studentNames as $s => $studentName) {
            $i = $s + 1;
            User::create([
                'name' => $studentName,
                'email' => "student{$i}@lgl.com",
                'password' => Hash::make('password'),
                'role' => 'student',
                'phone' => '+92 123 456 '.(8000 + $i),
                'date_of_birth' => now()->subYears(rand(18, 45))->format('Y-m-d'),
                'address' => 'Student Address '.$i.', Lahore, Pakistan',
                'emergency_contact' => '+92 123 999 '.(1000 + $i),
                'is_active' => true,
            ]);
        }
    }
}
