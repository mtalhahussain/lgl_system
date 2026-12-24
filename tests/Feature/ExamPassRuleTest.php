<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\BatchExam;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Setting;
use App\Models\StudentExamResult;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExamPassRuleTest extends TestCase
{
    use RefreshDatabase;

    private function batch(string $level = 'A1', ?User $teacher = null): Batch
    {
        $teacher ??= User::factory()->create(['role' => 'teacher']);
        $course = Course::firstOrCreate(['name' => "German $level", 'level' => $level], ['total_fee' => 30000,
            'teacher_per_student_amount' => 0, 'duration_weeks' => 8]);

        return Batch::create(['name' => "$level Morning", 'course_id' => $course->id, 'teacher_id' => $teacher->id,
            'start_date' => '2026-10-01', 'end_date' => '2026-12-31', 'status' => 'ongoing', 'max_students' => 20]);
    }

    private function enroll(Batch $batch): User
    {
        $student = User::factory()->create(['role' => 'student', 'is_active' => true]);
        Enrollment::create(['student_id' => $student->id, 'batch_id' => $batch->id,
            'enrollment_date' => '2026-10-01', 'total_fee' => 30000, 'status' => 'active']);

        return $student;
    }

    private function modulePayload(Batch $batch, array $extra = []): array
    {
        return $extra + ['batch_id' => $batch->id, 'name' => 'Rule exam', 'type' => 'final', 'exam_date' => '2026-12-20',
            'sections' => collect(BatchExam::SECTIONS)->map(fn ($name) => [
                'name' => $name, 'max_marks' => 25, 'passing_marks' => 15])->all()];
    }

    /** Grade through the HTTP endpoint with marks given in section order. */
    private function grade(BatchExam $exam, User $student, array $marks): StudentExamResult
    {
        $exam->load('sections');
        $payload = $exam->sections->values()->mapWithKeys(fn ($s, $i) => [$s->id => $marks[$i]])->all();
        $this->post(route('exams.results.store', $exam), ['student_id' => $student->id, 'marks' => $payload])
            ->assertSessionHasNoErrors();

        return StudentExamResult::where('batch_exam_id', $exam->id)->where('student_id', $student->id)->sole();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    public function test_requests_without_a_rule_keep_the_every_module_behaviour(): void
    {
        $batch = $this->batch();
        $student = $this->enroll($batch);
        $this->actingAs($this->admin())->post('/exams', $this->modulePayload($batch))->assertSessionHasNoErrors();
        $exam = BatchExam::sole();
        $this->assertSame(['modules', 'each_module', null], [$exam->marks_mode, $exam->pass_rule, $exam->pass_percent]);
        // 80 of 100 overall but Sprechen below its passing marks.
        $this->assertFalse($this->grade($exam, $student, [25, 25, 20, 10])->overall_passed);
    }

    public function test_existing_rows_default_to_every_module(): void
    {
        $exam = BatchExam::create(['batch_id' => $this->batch()->id, 'name' => 'Old', 'type' => 'final',
            'exam_date' => '2026-12-20', 'status' => 'scheduled'])->fresh();
        $this->assertSame('modules', $exam->marks_mode);
        $this->assertSame('each_module', $exam->pass_rule);
    }

    public function test_overall_rule_passes_on_total_percent_even_with_a_weak_module(): void
    {
        $batch = $this->batch();
        $pass = $this->enroll($batch);
        $fail = $this->enroll($batch);
        $this->actingAs($this->admin())->post('/exams', $this->modulePayload($batch, ['pass_rule' => 'overall', 'pass_percent' => 60]))
            ->assertSessionHasNoErrors();
        $exam = BatchExam::sole();
        $this->assertSame('60.00', $exam->pass_percent);
        // 60 of 100 exactly passes; Sprechen 10 is under its 15 module mark.
        $this->assertTrue($this->grade($exam, $pass, [20, 20, 10, 10])->overall_passed);
        // 59.99 of 100 fails.
        $this->assertFalse($this->grade($exam, $fail, [20, 20, 9.99, 10])->overall_passed);
        $this->get(route('exams.show', $exam))->assertOk()->assertSee('60 / 100')->assertSee('Overall 60%');
    }

    public function test_both_rule_needs_every_module_and_the_total(): void
    {
        $batch = $this->batch('B1');
        $weakModule = $this->enroll($batch);
        $lowTotal = $this->enroll($batch);
        $good = $this->enroll($batch);
        $this->actingAs($this->admin())->post('/exams', $this->modulePayload($batch, ['pass_rule' => 'both', 'pass_percent' => 70]))
            ->assertSessionHasNoErrors();
        $exam = BatchExam::sole();
        $this->assertFalse($this->grade($exam, $weakModule, [25, 25, 25, 10])->overall_passed);
        $this->assertFalse($this->grade($exam, $lowTotal, [15, 15, 15, 15])->overall_passed);
        $this->assertTrue($this->grade($exam, $good, [18, 18, 18, 18])->overall_passed);
    }

    public function test_results_explain_the_outcome_to_admin_and_student(): void
    {
        $batch = $this->batch('B1');
        $student = $this->enroll($batch);
        $admin = $this->admin();
        $this->actingAs($admin)->post('/exams', $this->modulePayload($batch, ['pass_rule' => 'both', 'pass_percent' => 70]));
        $both = BatchExam::sole();
        $this->assertSame('Below passing marks in Lesen and Sprechen. Total is below the required 70%.',
            $this->grade($both, $student, [15, 14, 15, 10])->failReason());
        $this->get(route('exams.show', $both))->assertOk()->assertSee('border-danger');
        $this->assertSame('Total is below the required 70%.', $this->grade($both, $student, [15, 15, 15, 15])->failReason());
        $this->get(route('exams.show', $both))->assertOk()->assertSee('pass 15 of 25')->assertDontSee('border-danger')->assertSee('Total is below the required 70%.');
        $this->actingAs($student)->get('/student/results')->assertOk()->assertSee('Total is below the required 70%.')
            ->assertSee('To pass: Pass every module and get at least 70% in total.')->assertSee('Needed');
    }

    public function test_overall_rule_does_not_show_a_module_fail_beside_a_pass(): void
    {
        $batch = $this->batch();
        $student = $this->enroll($batch);
        $this->actingAs($this->admin())->post('/exams', $this->modulePayload($batch, ['pass_rule' => 'overall', 'pass_percent' => 60]));
        $exam = BatchExam::sole();
        $this->assertNull($this->grade($exam, $student, [25, 25, 20, 10])->failReason());
        $this->get(route('exams.show', $exam))->assertOk()->assertSee('out of 25')->assertDontSee('border-danger');
        $this->actingAs($student)->get('/student/results')->assertOk()->assertSee('80 / 100 (80%)')
            ->assertSee('>Passed</span>', false)->assertDontSee('>Fail</span>', false)->assertDontSee('Needed');
    }

    public function test_total_only_quiz_with_overall_rule(): void
    {
        $batch = $this->batch();
        $student = $this->enroll($batch);
        $this->actingAs($this->admin())->post('/exams', [
            'batch_id' => $batch->id, 'name' => 'Vocabulary quiz', 'type' => 'quiz', 'exam_date' => '2026-12-20',
            'marks_mode' => 'total', 'total_max_marks' => 20, 'pass_rule' => 'overall', 'pass_percent' => 50,
            // Module inputs that a browser might still post are ignored in total mode.
            'sections' => [['name' => 'Hören', 'max_marks' => 25, 'passing_marks' => 15]],
        ])->assertSessionHasNoErrors();
        $exam = BatchExam::sole();
        $section = $exam->sections()->sole();
        $this->assertSame(['quiz', 'total', BatchExam::TOTAL_SECTION, '20.00', '10.00'],
            [$exam->type, $exam->marks_mode, $section->name, $section->max_marks, $section->passing_marks]);
        $this->assertTrue($this->grade($exam, $student, [12])->overall_passed);
        $this->actingAs($student)->get('/student/results')->assertOk()->assertSee('Vocabulary quiz')
            ->assertSee('Quiz')->assertSee('12 / 20')->assertSee('60%');
    }

    public function test_practice_quiz_without_pass_rule_records_marks_only(): void
    {
        $batch = $this->batch();
        $student = $this->enroll($batch);
        $admin = $this->admin();
        $this->actingAs($admin)->post('/exams', [
            'batch_id' => $batch->id, 'name' => 'Practice quiz', 'type' => 'quiz', 'exam_date' => '2026-12-20',
            'marks_mode' => 'total', 'total_max_marks' => 10, 'pass_rule' => 'none',
        ])->assertSessionHasNoErrors();
        $exam = BatchExam::sole();
        $this->assertNull($exam->pass_percent);
        $result = $this->grade($exam, $student, [3]);
        $this->assertNull($result->overall_passed);
        $this->get(route('exams.show', $exam))->assertOk()->assertSee('Marks only')->assertDontSee('Issue certificate');
        $this->actingAs($student)->get('/student/results')->assertOk()->assertSee('Marks only')
            // Upcoming, Today, Pending, Results, Passed, Failed.
            ->assertViewHas('kpis', fn ($items) => array_column($items, 'value') === [0, 0, 0, 1, 0, 0]);
    }

    public function test_invalid_combinations_are_rejected(): void
    {
        $batch = $this->batch();
        $this->actingAs($this->admin());
        $total = ['batch_id' => $batch->id, 'name' => 'Quiz', 'type' => 'quiz', 'exam_date' => '2026-12-20',
            'marks_mode' => 'total', 'total_max_marks' => 20];
        $this->post('/exams', $total + ['pass_rule' => 'each_module'])->assertSessionHasErrors('pass_rule');
        $this->post('/exams', $total + ['pass_rule' => 'both', 'pass_percent' => 60])->assertSessionHasErrors('pass_rule');
        $this->post('/exams', ['total_max_marks' => null] + $total + ['pass_rule' => 'none'])->assertSessionHasErrors('total_max_marks');
        $this->post('/exams', ['type' => 'final'] + $total + ['pass_rule' => 'overall', 'pass_percent' => 60])->assertSessionHasErrors('marks_mode');
        $this->post('/exams', $this->modulePayload($batch, ['pass_rule' => 'none']))->assertSessionHasErrors('pass_rule');
        $this->post('/exams', $this->modulePayload($batch, ['pass_rule' => 'overall']))->assertSessionHasErrors('pass_percent');
        $this->post('/exams', $this->modulePayload($batch, ['pass_rule' => 'overall', 'pass_percent' => 101]))->assertSessionHasErrors('pass_percent');
        $this->assertDatabaseCount('batch_exams', 0);
    }

    public function test_pass_rule_is_locked_after_grading(): void
    {
        $batch = $this->batch();
        $student = $this->enroll($batch);
        $this->actingAs($this->admin())->post('/exams', $this->modulePayload($batch, ['pass_rule' => 'overall', 'pass_percent' => 60]));
        $exam = BatchExam::sole();
        $this->grade($exam, $student, [20, 20, 20, 20]);
        $this->put(route('exams.update', $exam), $this->modulePayload($batch, ['pass_rule' => 'overall', 'pass_percent' => 70]))
            ->assertSessionHasErrors('sections');
        $this->put(route('exams.update', $exam), $this->modulePayload($batch, ['pass_rule' => 'each_module']))
            ->assertSessionHasErrors('sections');
        $this->put(route('exams.update', $exam), $this->modulePayload($batch, ['name' => 'Renamed', 'pass_rule' => 'overall', 'pass_percent' => 60]))
            ->assertSessionHasNoErrors();
        $this->assertSame(['Renamed', 'overall', '60.00'], [$exam->fresh()->name, $exam->fresh()->pass_rule, $exam->fresh()->pass_percent]);
    }

    public function test_ungraded_exam_can_switch_to_total_mode(): void
    {
        $batch = $this->batch();
        $this->actingAs($this->admin())->post('/exams', $this->modulePayload($batch, ['type' => 'class_test']));
        $exam = BatchExam::sole();
        $this->put(route('exams.update', $exam), ['batch_id' => $batch->id, 'name' => 'Short test', 'type' => 'quiz',
            'exam_date' => '2026-12-20', 'marks_mode' => 'total', 'total_max_marks' => 30, 'pass_rule' => 'overall', 'pass_percent' => 60])
            ->assertSessionHasNoErrors();
        $this->assertSame([BatchExam::TOTAL_SECTION], $exam->sections()->pluck('name')->all());
        $this->assertSame('18.00', $exam->sections()->value('passing_marks'));
    }

    public function test_level_defaults_and_institute_percent_reach_the_form(): void
    {
        $this->batch('A2');
        $this->batch('B1');
        $admin = $this->admin();
        $this->actingAs($admin)->put(route('settings.update'), ['exam_pass_percent' => 65])->assertSessionHasNoErrors();
        $this->assertSame('65', Setting::get('exam_pass_percent'));
        $this->assertSame('overall', BatchExam::defaultPassRule('A1'));
        $this->assertSame('overall', BatchExam::defaultPassRule('A2'));
        $this->assertSame('each_module', BatchExam::defaultPassRule('B1'));
        $this->assertSame('each_module', BatchExam::defaultPassRule('C2'));
        $this->get(route('exams.create'))->assertOk()
            ->assertSee('data-default-rule="overall"', false)
            ->assertSee('data-default-rule="each_module"', false)
            ->assertSee('name="pass_percent"', false)
            ->assertSee('value="65"', false);
        $this->put(route('settings.update'), ['exam_pass_percent' => 0])->assertSessionHasErrors('exam_pass_percent');
    }
}
