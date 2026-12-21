<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\BatchExam;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\ExamGradingService;
use App\Services\ExamProgressService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExamProgressTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    private function batch(?User $teacher = null, string $name = 'A1 Morning'): Batch
    {
        $teacher ??= User::factory()->create(['role' => 'teacher']);
        $course = Course::firstOrCreate(['name' => 'German A1', 'level' => 'A1'], ['total_fee' => 30000,
            'teacher_per_student_amount' => 0, 'duration_weeks' => 8]);

        return Batch::create(['name' => $name, 'course_id' => $course->id, 'teacher_id' => $teacher->id,
            'start_date' => '2026-10-01', 'end_date' => '2026-12-31', 'status' => 'ongoing', 'max_students' => 20]);
    }

    private function enroll(Batch $batch, string $name): User
    {
        $student = User::factory()->create(['role' => 'student', 'is_active' => true, 'name' => $name]);
        Enrollment::create(['student_id' => $student->id, 'batch_id' => $batch->id,
            'enrollment_date' => '2026-10-01', 'total_fee' => 30000, 'status' => 'active']);

        return $student;
    }

    /** @param  array<string,array{0:float,1:float}>  $sections  name => [max, passing] */
    private function exam(Batch $batch, string $type, array $sections, string $rule = 'each_module', ?float $percent = null): BatchExam
    {
        $mode = array_keys($sections) === [BatchExam::TOTAL_SECTION] ? 'total' : 'modules';
        $exam = BatchExam::create(['batch_id' => $batch->id, 'name' => ucfirst($type).' '.uniqid(), 'type' => $type,
            'exam_date' => '2026-12-01', 'status' => 'scheduled', 'marks_mode' => $mode,
            'pass_rule' => $rule, 'pass_percent' => $percent]);
        $sort = 1;
        foreach ($sections as $name => [$max, $pass]) {
            $exam->sections()->create(['name' => $name, 'max_marks' => $max, 'passing_marks' => $pass, 'sort' => $sort++]);
        }

        return $exam->load('sections');
    }

    /** @param  array<string,float>  $marks  section name => marks */
    private function grade(BatchExam $exam, User $student, array $marks): void
    {
        $payload = $exam->sections->mapWithKeys(fn ($s) => [$s->id => $marks[$s->name]])->all();
        app(ExamGradingService::class)->saveStudentResult($exam, $student->id, $payload, $this->admin);
    }

    /** Ali: final 80%, Hören quiz 40%, total quiz 90%. Sara: only the final. */
    private function scenario(?User $teacher = null): array
    {
        $batch = $this->batch($teacher);
        $ali = $this->enroll($batch, 'Ali Khan');
        $sara = $this->enroll($batch, 'Sara Malik');
        $this->enroll($batch, 'Zain Ungraded');
        $final = $this->exam($batch, 'final', ['Hören' => [25, 15], 'Lesen' => [25, 15], 'Schreiben' => [25, 15], 'Sprechen' => [25, 15]]);
        $this->grade($final, $ali, ['Hören' => 20, 'Lesen' => 25, 'Schreiben' => 20, 'Sprechen' => 15]);
        $this->grade($final, $sara, ['Hören' => 25, 'Lesen' => 10, 'Schreiben' => 20, 'Sprechen' => 25]);
        $listening = $this->exam($batch, 'quiz', ['Hören' => [10, 5]]);
        $this->grade($listening, $ali, ['Hören' => 4]);
        $total = $this->exam($batch, 'quiz', [BatchExam::TOTAL_SECTION => [20, 0]], 'none');
        $this->grade($total, $ali, [BatchExam::TOTAL_SECTION => 18]);

        return compact('batch', 'ali', 'sara');
    }

    public function test_service_averages_exam_percentages_and_module_percentages(): void
    {
        ['batch' => $batch, 'ali' => $ali, 'sara' => $sara] = $this->scenario();
        $report = app(ExamProgressService::class)->forBatch($batch);
        $this->assertSame(3, $report['exam_count']);
        $rows = collect($report['rows'])->keyBy(fn ($row) => $row['student']->id);

        $a = $rows[$ali->id];
        $this->assertSame(3, $a['graded']);
        // (80 + 40 + 90) / 3
        $this->assertSame(70.0, $a['overall']);
        // Hören (80 + 40) / 2; total-only quizzes do not count towards modules.
        $this->assertSame(['Hören' => 60.0, 'Lesen' => 100.0, 'Schreiben' => 80.0, 'Sprechen' => 60.0], $a['modules']);
        $this->assertSame('Hören', $a['weakest']);
        $this->assertSame([1, 1, 1], [$a['passed'], $a['failed'], $a['marks_only']]);
        // Ties (Hören and Sprechen at 60) go to the first module in Goethe order.

        $s = $rows[$sara->id];
        $this->assertSame(80.0, $s['overall']);
        $this->assertSame('Lesen', $s['weakest']);

        $z = collect($report['rows'])->firstWhere('student.name', 'Zain Ungraded');
        $this->assertSame([0, null, null], [$z['graded'], $z['overall'], $z['weakest']]);
        // Batch module average is the mean of student module averages.
        $this->assertSame(['Hören' => 80.0, 'Lesen' => 70.0, 'Schreiben' => 80.0, 'Sprechen' => 80.0], $report['batch_modules']);
    }

    public function test_type_filter_limits_the_exams_used(): void
    {
        ['batch' => $batch, 'ali' => $ali] = $this->scenario();
        $report = app(ExamProgressService::class)->forBatch($batch, 'quiz');
        $this->assertSame(2, $report['exam_count']);
        $a = collect($report['rows'])->firstWhere('student.id', $ali->id);
        $this->assertSame(65.0, $a['overall']);
        $this->assertSame(['Hören' => 40.0, 'Lesen' => null, 'Schreiben' => null, 'Sprechen' => null], $a['modules']);
        // One module with data is not enough to call it the weakest.
        $this->assertNull($a['weakest']);
    }

    public function test_admin_page_shows_batch_report_and_exports_csv(): void
    {
        ['batch' => $batch, 'ali' => $ali] = $this->scenario();
        $this->actingAs($this->admin)->get(route('exams.progress'))->assertOk()->assertSee('Choose a batch');
        $this->get(route('exams.progress', ['batch' => $batch->id]))->assertOk()
            ->assertSee('Ali Khan')->assertSee($ali->student_id)->assertSee('70%')->assertSee('Weakest')
            ->assertSee('Zain Ungraded');
        $this->get(route('exams.index'))->assertOk()->assertSee(route('exams.progress'), false);
        $csv = $this->get(route('exams.progress', ['batch' => $batch->id, 'format' => 'csv']));
        $csv->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $body = $csv->streamedContent();
        $this->assertStringContainsString('"Student ID",Student,"Exams graded","Overall average %"', $body);
        $this->assertStringContainsString($ali->student_id.',"Ali Khan",3,70,60,100,80,60,Hören,1,1,1', $body);
    }

    public function test_teacher_sees_only_assigned_batches_and_cannot_export(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        ['batch' => $batch] = $this->scenario($teacher);
        $other = $this->batch(null, 'Other batch');
        $this->actingAs($teacher)->get(route('exams.progress', ['batch' => $batch->id]))->assertOk()->assertSee('Ali Khan')
            ->assertDontSee('Other batch')->assertDontSee('Export CSV');
        $this->get(route('exams.progress', ['batch' => $other->id]))->assertForbidden();
        $this->get(route('exams.progress', ['batch' => $batch->id, 'format' => 'csv']))->assertForbidden();
    }

    public function test_staff_need_exam_view_permission_for_progress(): void
    {
        ['batch' => $batch] = $this->scenario();
        $staff = User::factory()->create(['role' => 'staff', 'is_active' => true, 'email' => 'desk@example.test',
            'designation' => 'Receptionist', 'salary_type' => 'monthly']);
        $this->actingAs($staff)->get(route('exams.progress', ['batch' => $batch->id]))->assertForbidden();
        $this->actingAs($this->admin)->put('/accounts/permissions', ['permissions' => ['staff' => ['exams' => ['view' => '1']]]])
            ->assertRedirect(route('accounts.permissions.edit'));
        RolePermission::flushCache();
        $this->actingAs($staff)->get(route('exams.progress', ['batch' => $batch->id]))->assertOk()->assertSee('Ali Khan')->assertSee('Export CSV');
        $this->get(route('exams.progress', ['batch' => $batch->id, 'format' => 'csv']))->assertOk();
    }

    public function test_invalid_filters_are_rejected_and_students_are_denied(): void
    {
        ['batch' => $batch, 'ali' => $ali] = $this->scenario();
        $this->actingAs($this->admin)->getJson(route('exams.progress', ['batch' => $batch->id, 'type' => 'bogus']))
            ->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->actingAs($ali)->get(route('exams.progress', ['batch' => $batch->id]))->assertForbidden();
    }

    public function test_student_my_result_shows_own_progress_only(): void
    {
        ['ali' => $ali, 'sara' => $sara] = $this->scenario();
        $this->actingAs($ali)->get('/student/results')->assertOk()
            ->assertSee('My progress')->assertSee('70%')->assertSee('Weakest module: Hören')
            ->assertViewHas('progress', fn ($items) => count($items) === 1 && $items[0]['graded'] === 3);
        $this->actingAs($sara)->get('/student/results')->assertOk()
            ->assertSee('Weakest module: Lesen')->assertDontSee('Weakest module: Hören');
    }
}
