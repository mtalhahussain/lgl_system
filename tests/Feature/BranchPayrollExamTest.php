<?php

namespace Tests\Feature;

use App\Biometric\BiometricCode;
use App\Models\Batch;
use App\Models\BatchExam;
use App\Models\Branch;
use App\Models\Course;
use App\Models\StudentCertificate;
use App\Models\TeacherDue;
use App\Models\User;
use App\Support\BranchContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BranchPayrollExamTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $main;

    private Branch $isb;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->main = Branch::sole();
        $this->isb = Branch::create(['name' => 'Islamabad', 'code' => 'ISB']);
    }

    private function person(string $role, Branch $branch, array $extra = []): User
    {
        $user = User::factory()->create(['role' => $role, 'is_active' => true] + $extra);
        $user->forceFill(['branch_id' => $branch->id])->save();

        return $user;
    }

    private function batch(User $teacher, Branch $branch, string $name): Batch
    {
        $course = Course::firstOrCreate(['name' => 'German A1', 'level' => 'A1'], ['total_fee' => '100.00',
            'teacher_per_student_amount' => 0, 'duration_weeks' => 12, 'is_active' => true]);

        return Batch::forceCreate(['course_id' => $course->id, 'teacher_id' => $teacher->id, 'name' => $name,
            'start_date' => today(), 'status' => 'ongoing', 'max_students' => 10, 'branch_id' => $branch->id]);
    }

    private function workIn(Branch|string $branch): void
    {
        $this->actingAs($this->admin)->post(route('branch-context.switch'), ['branch' => $branch instanceof Branch ? (string) $branch->id : $branch]);
    }

    public function test_monthly_salaries_are_generated_and_paid_in_the_home_branch(): void
    {
        $salary = ['salary_type' => 'monthly', 'monthly_salary' => '500.00'];
        $mainTeacher = $this->person('teacher', $this->main, $salary + ['name' => 'Main Teacher']);
        $isbTeacher = $this->person('teacher', $this->isb, $salary + ['name' => 'Isb Teacher']);
        $isbTeacher->branches()->attach($this->main); // also teaches in Main, salary stays in Islamabad
        $this->person('staff', $this->main, $salary + ['name' => 'Main Guard', 'designation' => 'Guard']);
        $period = now()->format('Y-m');

        $this->workIn('all');
        $this->post(route('payroll.salaries'), ['period' => $period])->assertSessionHas('error');
        $this->assertSame(0, TeacherDue::withoutGlobalScopes()->count());

        $this->workIn($this->main);
        $this->post(route('payroll.salaries'), ['period' => $period])->assertSessionHasNoErrors();
        $mainDues = TeacherDue::withoutGlobalScopes()->get();
        $this->assertCount(2, $mainDues);
        $this->assertNotContains($isbTeacher->id, $mainDues->pluck('teacher_id'));
        $this->assertSame([$this->main->id], $mainDues->pluck('branch_id')->unique()->values()->all());

        $this->workIn($this->isb);
        $this->post(route('payroll.salaries'), ['period' => $period])->assertSessionHasNoErrors();
        $isbDue = TeacherDue::withoutGlobalScopes()->where('teacher_id', $isbTeacher->id)->sole();
        $this->assertSame($this->isb->id, $isbDue->branch_id);
        $this->post(route('payroll.pay', $isbDue), ['amount' => '500.00', 'method' => 'cash', 'submission_key' => str_repeat('k', 20)])
            ->assertSessionHasNoErrors();
        $this->assertStringStartsWith('ISB-PAY-', $isbDue->payouts()->sole()->voucher_number);

        // Main cannot open or pay the Islamabad due.
        $this->workIn($this->main);
        $this->post(route('payroll.pay', $isbDue), ['amount' => '1.00', 'method' => 'cash', 'submission_key' => str_repeat('m', 20)])->assertNotFound();
        $this->get(route('payroll.slip.pdf', $isbDue->payouts()->sole()))->assertNotFound();
        $this->assertSame([$mainTeacher->id], TeacherDue::withoutGlobalScopes()->where('kind', 'salary')->where('branch_id', $this->main->id)
            ->where('teacher_id', $mainTeacher->id)->pluck('teacher_id')->all());
    }

    public function test_exams_and_certificates_stay_within_their_branch_with_one_certificate_sequence(): void
    {
        $isbTeacher = $this->person('teacher', $this->isb);
        $isbBatch = $this->batch($isbTeacher, $this->isb, 'Batch ISB');
        $exam = BatchExam::forceCreate(['batch_id' => $isbBatch->id, 'name' => 'Quiz ISB', 'type' => 'quiz', 'exam_date' => today(), 'status' => 'scheduled']);
        $certificates = [];
        foreach (['main' => $this->main, 'isb' => $this->isb] as $key => $branch) {
            $student = $this->person('student', $branch, ['name' => 'Student '.strtoupper($key)]);
            $certificates[$key] = StudentCertificate::create(['student_id' => $student->id, 'student_name' => $student->name, 'level' => 'A1',
                'completion_date' => today(), 'certificate_number' => StudentCertificate::nextNumber('A1'), 'issued_by' => $this->admin->id, 'issued_at' => now()]);
        }
        $this->assertNotSame($certificates['main']->certificate_number, $certificates['isb']->certificate_number);

        $this->workIn($this->main);
        $this->get(route('exams.index'))->assertOk()->assertDontSee('Quiz ISB');
        $this->get(route('exams.show', $exam))->assertNotFound();
        $this->get(route('exams.progress', ['batch' => $isbBatch->id]))->assertNotFound();
        $this->get(route('certificates.index'))->assertOk()->assertSee('Student MAIN')->assertDontSee('Student ISB');
        $this->get(route('certificates.pdf', $certificates['isb']))->assertNotFound();

        // A number issued while working in one branch still continues the institute-wide sequence.
        $this->workIn($this->isb);
        $this->get(route('exams.show', $exam))->assertOk()->assertSee('Quiz ISB');
        $this->get(route('certificates.index'))->assertOk()->assertSee('Student ISB')->assertDontSee('Student MAIN');
    }

    public function test_machine_employee_numbers_stay_unique_across_branches(): void
    {
        $mainStudent = $this->person('student', $this->main);
        $isbStudent = $this->person('student', $this->isb);
        $isbStudent->forceFill(['device_employee_no' => null])->saveQuietly();
        // The Main student already holds the number the Islamabad student would prefer.
        $mainStudent->forceFill(['device_employee_no' => (string) $isbStudent->id])->saveQuietly();
        $staff = $this->person('staff', $this->isb, ['designation' => 'Front desk']);

        app(BranchContext::class)->resolve($staff, null); // working in Islamabad only
        $code = app(BiometricCode::class)->ensure($isbStudent->fresh());
        app(BranchContext::class)->reset();
        $this->assertNotSame((string) $isbStudent->id, $code);
        $this->assertSame(1, User::where('device_employee_no', $code)->count());
    }
}
