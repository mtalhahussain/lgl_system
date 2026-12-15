<?php

namespace App\Support;

use App\Models\Enrollment;

class EnrollmentLink
{
    public static function detail(Enrollment $enrollment): string
    {
        // Staff may have access to admissions without access to student profiles.
        return can_route('students.show')
            ? route('students.show', ['student' => $enrollment->student_id, 'admission' => $enrollment->id])
            : route('enrollments.show', $enrollment);
    }
}
