<?php

namespace Database\Seeders;

use App\Models\Batch;
use App\Models\BatchTeacherEarning;
use App\Models\Course;
use App\Models\User;
use App\Services\EnrollmentService;
use App\Services\PaymentService;
use App\Support\Money;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class BatchSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed demo batches, teacher earnings, enrollments and part-payments.
     * Requires admin, teachers, students and courses to exist first.
     */
    public function run(): void
    {
        // 5 batches, each with its own distinct set of students (no student is
        // shared between batches). Each batch has exactly ONE teacher, paid a
        // per-student amount (5k / 10k per student).
        $admin = User::where('role', 'admin')->orderBy('id')->firstOrFail();
        $courses = Course::all();
        $teachers = User::teachers()->get();
        $students = User::students()->orderBy('id')->get();
        $salaryOptions = [5000, 10000];

        // Split the students into 5 non-overlapping groups
        $batchCount = 5;
        $studentGroups = $students->split($batchCount);

        foreach ($studentGroups as $index => $groupStudents) {
            $course = $courses[$index % $courses->count()];

            // One teacher per batch (rotate so each batch gets a different teacher)
            $teacher = $teachers[$index % $teachers->count()];
            $salary = $salaryOptions[array_rand($salaryOptions)];

            $batch = Batch::create([
                'course_id' => $course->id,
                'teacher_id' => $teacher->id,
                'name' => $course->level.'-'.now()->year.'-'.str_pad($index + 1, 2, '0', STR_PAD_LEFT),
                'start_date' => now()->subDays(rand(7, 30)),
                'end_date' => now()->addDays(rand(60, 120)),
                'max_students' => max(15, $groupStudents->count()),
                'status' => 'ongoing',
                'meeting_platform' => ['in_person', 'zoom', 'google_meet'][rand(0, 2)],
                'meeting_link' => rand(0, 1) ? 'https://zoom.us/j/123456789' : null,
                'notes' => 'Active batch for '.$course->name,
            ]);

            // Record this batch's single teacher on a per-student amount of 5k or 10k
            BatchTeacherEarning::create([
                'batch_id' => $batch->id,
                'teacher_id' => $teacher->id,
                'salary_type' => 'per_student',
                'salary_amount' => $salary,
            ]);

            // Enroll this batch's distinct students and record a demo part-payment
            foreach ($groupStudents as $student) {
                $enrollment = app(EnrollmentService::class)->enrollStudent(
                    $student->id, $batch->id, rand(0, 1) ? 10 : 0, 3
                );
                $net = Money::minor($enrollment->total_fee) - Money::minor($enrollment->discount_amount);
                app(PaymentService::class)->pay(
                    $enrollment->id, Money::decimal(intdiv($net, 2)), 'cash',
                    (string) Str::uuid(), $admin, 'Demo seed payment'
                );
            }
        }
    }
}
