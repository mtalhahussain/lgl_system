<?php

namespace Database\Seeders;

use App\Models\Course;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class CourseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed demo German courses A1-C2.
     */
    public function run(): void
    {
        $courses = [
            [
                'name' => 'German for Beginners',
                'level' => 'A1',
                'description' => 'Introduction to German language for complete beginners',
                'total_fee' => 35000,
                'teacher_per_student_amount' => 5000,
                'duration_weeks' => 12,
                'sessions_per_week' => 2,
                'session_duration_minutes' => 90,
            ],
            [
                'name' => 'German Elementary',
                'level' => 'A2',
                'description' => 'Elementary German language course',
                'total_fee' => 37000,
                'teacher_per_student_amount' => 5200,
                'duration_weeks' => 12,
                'sessions_per_week' => 2,
                'session_duration_minutes' => 90,
            ],
            [
                'name' => 'German Intermediate',
                'level' => 'B1',
                'description' => 'Intermediate German language course',
                'total_fee' => 40000,
                'teacher_per_student_amount' => 5500,
                'duration_weeks' => 14,
                'sessions_per_week' => 2,
                'session_duration_minutes' => 90,
            ],
            [
                'name' => 'German Upper Intermediate',
                'level' => 'B2',
                'description' => 'Upper intermediate German language course',
                'total_fee' => 42000,
                'teacher_per_student_amount' => 5700,
                'duration_weeks' => 14,
                'sessions_per_week' => 2,
                'session_duration_minutes' => 90,
            ],
            [
                'name' => 'German Advanced',
                'level' => 'C1',
                'description' => 'Advanced German language course',
                'total_fee' => 45000,
                'teacher_per_student_amount' => 6000,
                'duration_weeks' => 16,
                'sessions_per_week' => 2,
                'session_duration_minutes' => 90,
            ],
            [
                'name' => 'German Proficiency',
                'level' => 'C2',
                'description' => 'German proficiency course for native-level speakers',
                'total_fee' => 48000,
                'teacher_per_student_amount' => 6500,
                'duration_weeks' => 16,
                'sessions_per_week' => 2,
                'session_duration_minutes' => 90,
            ],
        ];

        foreach ($courses as $courseData) {
            Course::create($courseData);
        }
    }
}
