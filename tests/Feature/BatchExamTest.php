<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\BatchExam;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\RolePermission;
use App\Models\StudentCertificate;
use App\Models\StudentExamResult;
use App\Models\StudentExamSectionMark;
use App\Models\User;
use App\Services\ExamGradingService;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BatchExamTest extends TestCase
{
    use RefreshDatabase;

    public function test_my_result_filters_and_counts_are_scoped_to_the_student(): void
    {
        $student = User::factory()->create(['role' => 'student', 'is_active' => true]);
        $other = User::factory()->create(['role' => 'student', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch();
        $batch->update(['name' => 'My visible batch']);
        $this->enroll($batch, $student);
        $scheduled = $this->examWithSections($batch);
        $scheduled->update(['name' => 'Upcoming language exam', 'exam_date' => today()->addDay()]);
        $graded = $this->examWithSections($batch);
        $graded->update(['name' => 'Recorded language exam']);
        app(ExamGradingService::class)->saveStudentResult($graded, $student->id, $this->marksFor($graded, 20), $admin);
        $foreignBatch = $this->batch();
        $foreignBatch->update(['name' => 'Private other batch']);
        $this->enroll($foreignBatch, $other);
        $foreign = $this->examWithSections($foreignBatch);
        app(ExamGradingService::class)->saveStudentResult($foreign, $other->id, $this->marksFor($foreign, 0), $admin);
        $this->actingAs($student)->get('/student/results')->assertOk()->assertSee('My Result')
            ->assertSee('All Exams')->assertSee('View result details')->assertSee('80 / 100')
            ->assertDontSee('Results available')->assertDontSee('name="batch_id"', false)->assertDontSee('Search exam name')
            ->assertDontSee('Private other batch')->assertViewHas('kpis', fn ($items) => array_column($items, 'value') === [1, 0, 1, 0]);
        $this->get('/student/results?status=scheduled')->assertOk()
            ->assertViewHas('scheduledExams', fn ($items) => $items->count() === 1)
            ->assertViewHas('results', fn ($items) => $items->isEmpty());
        $this->get('/student/results?status=passed&batch_id='.$batch->id)->assertOk()
            ->assertViewHas('results', fn ($items) => $items->count() === 1)
            ->assertViewHas('scheduledExams', fn ($items) => $items->isEmpty());
        $this->get('/student/results?search=Upcoming')->assertOk()->assertSee('Upcoming language exam')
            ->assertDontSee('Recorded language exam');
        $this->get('/student/results?status=failed')->assertOk()->assertSee('No matching exams or results')->assertSee('Clear filters');
        $this->getJson('/student/results?batch_id='.$foreignBatch->id)->assertUnprocessable()->assertJsonValidationErrors('batch_id');
    }

    public function test_student_exam_notifications_open_scoped_schedule_including_historical_links(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $student = User::factory()->create(['role' => 'student', 'is_active' => true]);
        $batch = $this->batch();
        Enrollment::create(['student_id' => $student->id, 'batch_id' => $batch->id,
            'enrollment_date' => today(), 'total_fee' => 30000, 'status' => 'active']);
        $this->actingAs($admin)->post('/exams', [
            'batch_id' => $batch->id, 'name' => 'My scheduled exam', 'type' => 'final',
            'exam_date' => today()->addWeek()->toDateString(),
            'sections' => collect(BatchExam::SECTIONS)->map(fn ($name) => ['name' => $name, 'max_marks' => 25, 'passing_marks' => 15])->all(),
        ])->assertRedirect();
        $exam = BatchExam::where('name', 'My scheduled exam')->sole();
        $notice = $student->notifications()->sole();
        $this->assertSame(route('student.results'), $notice->data['url']);
        $unrelated = $this->examWithSections($this->batch());
        $unrelated->update(['name' => 'Unrelated private exam']);
        // Existing notifications are adapted for display without rewriting their history.
        $legacyUrl = 'http://localhost:8000/exams/'.$exam->id;
        $notice->update(['data' => array_replace($notice->data, ['url' => $legacyUrl])]);
        $this->actingAs($student)->get('/notifications/feed')->assertOk()
            ->assertJsonPath('items.0.url', route('student.results'));
        $this->get('/notifications')->assertOk()->assertSee(route('student.results'), false)
            ->assertDontSee('href="'.$legacyUrl.'"', false);
        $this->assertSame($legacyUrl, $notice->fresh()->data['url']);
        $this->get('/student/results')->assertOk()->assertSee('My scheduled exam')->assertDontSee('Unrelated private exam')
            ->assertSee('<h2>Exams</h2>', false)->assertDontSee('<h2>Results</h2>', false)
            ->assertDontSee('My Results')->assertDontSee('<span class="badge bg-success">Passed</span>', false)
            ->assertDontSee('<span class="badge bg-danger">Failed</span>', false);
        $this->get('/exams/'.$exam->id)->assertForbidden();
        $this->assertSame(route('exams.show', $exam), app(NotificationService::class)
            ->destinationFor($admin, ['type' => 'exam', 'url' => route('exams.show', $exam)]));
    }

    public function test_my_result_shows_search_for_six_exams_and_batch_filter_for_multiple_batches(): void
    {
        $student = User::factory()->create(['role' => 'student']);
        $batch = $this->batch();
        $this->enroll($batch, $student);
        $this->enroll($this->batch(), $student);
        for ($i = 0; $i < 5; $i++) {
            $this->examWithSections($batch);
        }
        $this->actingAs($student)->get('/student/results')->assertOk()
            ->assertSee('name="batch_id"', false)->assertDontSee('Search exam name');
        $this->examWithSections($batch);
        $this->get('/student/results?status=failed')->assertOk()->assertSee('Search exam name');
    }

    public function test_ungraded_status_changes_by_date_until_each_students_own_result_is_recorded(): void
    {
        $this->travelTo(today()->setTime(23, 59));
        $batch = $this->batch();
        $student = User::factory()->create(['role' => 'student']);
        $other = User::factory()->create(['role' => 'student']);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->enroll($batch, $student);
        $this->enroll($batch, $other);
        $exam = $this->examWithSections($batch);
        $exam->update(['exam_date' => today()->addDay()]);
        $this->actingAs($student)->get('/student/results?status=upcoming')->assertOk()
            ->assertSee('>Upcoming</span>', false)->assertSee($exam->name);
        $this->travel(2)->minutes();
        $this->get('/student/results?status=today')->assertOk()->assertSee('>Today</span>', false)->assertSee($exam->name);
        $this->get('/student/results?status=upcoming')->assertSee($exam->name)->assertSee('>Today</span>', false)
            ->assertViewHas('kpis', fn ($items) => array_column($items, 'value') === [1, 0, 0, 0]);
        $this->travel(1)->day();
        $this->get('/student/results?status=pending')->assertOk()->assertSee('>Result Pending</span>', false)
            ->assertViewHas('kpis', fn ($items) => array_column($items, 'value') === [0, 1, 0, 0]);
        app(ExamGradingService::class)->saveStudentResult($exam, $student->id, $this->marksFor($exam, 20), $admin);
        $this->get('/student/results?status=pending')->assertDontSee($exam->name);
        $this->get('/student/results?status=passed')->assertSee($exam->name)->assertSee('>Passed</span>', false);
        $this->actingAs($other)->get('/student/results?status=pending')->assertSee($exam->name);
    }

    private function batch(?User $teacher = null): Batch
    {
        $teacher ??= User::factory()->create(['role' => 'teacher']);
        $course = Course::firstOrCreate(['name' => 'German A1', 'level' => 'A1'], ['total_fee' => 30000,
            'teacher_per_student_amount' => 0, 'duration_weeks' => 8]);

        return Batch::create(['name' => 'A1 Morning', 'course_id' => $course->id, 'teacher_id' => $teacher->id,
            'start_date' => '2026-10-01', 'end_date' => '2026-12-31', 'status' => 'ongoing', 'max_students' => 20]);
    }

    public function test_exam_seeds_four_named_sections_with_given_marks(): void
    {
        $batch = $this->batch();
        $exam = BatchExam::create(['batch_id' => $batch->id, 'name' => 'A1 Final',
            'type' => 'final', 'exam_date' => '2026-12-20', 'status' => 'scheduled']);

        $exam->seedDefaultSections([
            'Hören' => ['max' => 25, 'pass' => 15],
            'Lesen' => ['max' => 25, 'pass' => 15],
            'Schreiben' => ['max' => 25, 'pass' => 15],
            'Sprechen' => ['max' => 25, 'pass' => 15],
        ]);

        $sections = $exam->sections()->orderBy('sort')->get();
        $this->assertSame(['Hören', 'Lesen', 'Schreiben', 'Sprechen'], $sections->pluck('name')->all());
        $this->assertSame('25.00', $sections->first()->max_marks);
        $this->assertSame('15.00', $sections->first()->passing_marks);
        $this->assertSame($batch->id, $exam->batch->id);
    }

    private function examWithSections(Batch $batch): BatchExam
    {
        $exam = BatchExam::create(['batch_id' => $batch->id, 'name' => 'A1 Final',
            'type' => 'final', 'exam_date' => '2026-12-20', 'status' => 'scheduled']);
        $exam->seedDefaultSections([
            'Hören' => ['max' => 25, 'pass' => 15], 'Lesen' => ['max' => 25, 'pass' => 15],
            'Schreiben' => ['max' => 25, 'pass' => 15], 'Sprechen' => ['max' => 25, 'pass' => 15],
        ]);

        return $exam->load('sections');
    }

    public function test_overall_pass_requires_every_section_passed(): void
    {
        $batch = $this->batch();
        $exam = $this->examWithSections($batch);
        $student = User::factory()->create(['role' => 'student']);

        $result = StudentExamResult::create(['batch_exam_id' => $exam->id, 'student_id' => $student->id,
            'overall_passed' => false, 'graded_by' => null, 'graded_at' => now()]);

        foreach ($exam->sections as $i => $section) {
            $marks = $i === 0 ? 10 : 20;
            $result->sectionMarks()->create(['exam_section_id' => $section->id,
                'marks_obtained' => $marks, 'passed' => $marks >= (float) $section->passing_marks]);
        }

        $this->assertFalse($result->fresh()->computeOverallPassed());

        $result->sectionMarks()->where('exam_section_id', $exam->sections->first()->id)
            ->update(['marks_obtained' => 18, 'passed' => true]);
        $this->assertTrue($result->fresh()->load('sectionMarks', 'batchExam.sections')->computeOverallPassed());
    }

    public function test_overall_pass_is_false_when_a_section_mark_is_missing(): void
    {
        $batch = $this->batch();
        $exam = $this->examWithSections($batch);
        $student = User::factory()->create(['role' => 'student']);

        $result = StudentExamResult::create(['batch_exam_id' => $exam->id, 'student_id' => $student->id,
            'overall_passed' => false, 'graded_at' => now()]);
        foreach ($exam->sections->take(3) as $section) {
            $result->sectionMarks()->create(['exam_section_id' => $section->id, 'marks_obtained' => 20, 'passed' => true]);
        }

        $this->assertFalse($result->fresh()->load('sectionMarks', 'batchExam.sections')->computeOverallPassed());
    }

    /** @return array<int,float> section_id => marks */
    private function marksFor(BatchExam $exam, float $value): array
    {
        return $exam->sections->mapWithKeys(fn ($s) => [$s->id => $value])->all();
    }

    public function test_service_saves_marks_computes_pass_and_audits(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch();
        $exam = $this->examWithSections($batch);
        $student = User::factory()->create(['role' => 'student']);

        $result = app(ExamGradingService::class)->saveStudentResult($exam, $student->id, $this->marksFor($exam, 20), $admin);

        $this->assertTrue($result->overall_passed);
        $this->assertSame(4, $result->sectionMarks()->count());
        $this->assertSame(4, $result->sectionMarks()->where('passed', true)->count());
        $this->assertSame($admin->id, $result->graded_by);
        $this->assertSame(1, AuditLog::where('action', 'exam.result_graded')
            ->where('subject_type', 'student_exam_result')->where('subject_id', $result->id)->count());
    }

    public function test_service_rejects_marks_outside_range(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch();
        $exam = $this->examWithSections($batch);
        $student = User::factory()->create(['role' => 'student']);

        $over = $this->marksFor($exam, 20);
        $over[$exam->sections->first()->id] = 999;

        $this->expectException(ValidationException::class);
        app(ExamGradingService::class)->saveStudentResult($exam, $student->id, $over, $admin);
    }

    public function test_service_is_idempotent_and_updates_on_resave(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch();
        $exam = $this->examWithSections($batch);
        $student = User::factory()->create(['role' => 'student']);
        $svc = app(ExamGradingService::class);

        $svc->saveStudentResult($exam, $student->id, $this->marksFor($exam, 20), $admin);
        $svc->saveStudentResult($exam, $student->id, $this->marksFor($exam, 22), $admin);

        $this->assertSame(1, StudentExamResult::where('batch_exam_id', $exam->id)->where('student_id', $student->id)->count());
        $result = StudentExamResult::where('batch_exam_id', $exam->id)->where('student_id', $student->id)->first();
        $this->assertSame('22.00', $result->sectionMarks->first()->marks_obtained);
    }

    public function test_service_blocks_pass_to_fail_edit_while_certificate_is_live(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch();
        $exam = $this->examWithSections($batch);
        $student = User::factory()->create(['role' => 'student']);
        $svc = app(ExamGradingService::class);

        $result = $svc->saveStudentResult($exam, $student->id, $this->marksFor($exam, 20), $admin);

        StudentCertificate::create(['student_id' => $student->id, 'student_exam_result_id' => $result->id,
            'student_name' => 'X', 'level' => 'A1', 'completion_date' => '2026-12-20',
            'certificate_number' => 'LGL-A1-2026-050', 'issued_by' => $admin->id, 'issued_at' => now()]);

        $fail = $this->marksFor($exam, 20);
        $fail[$exam->sections->first()->id] = 5;

        try {
            $svc->saveStudentResult($exam, $student->id, $fail, $admin);
            $this->fail('Expected a validation exception.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('LGL-A1-2026-050', $e->getMessage());
        }

        $this->assertTrue($result->fresh()->overall_passed, 'Result must be unchanged after a blocked edit.');
    }

    public function test_service_allows_pass_to_fail_edit_after_certificate_revoked(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch();
        $exam = $this->examWithSections($batch);
        $student = User::factory()->create(['role' => 'student']);
        $svc = app(ExamGradingService::class);

        $result = $svc->saveStudentResult($exam, $student->id, $this->marksFor($exam, 20), $admin);
        StudentCertificate::create(['student_id' => $student->id, 'student_exam_result_id' => $result->id,
            'student_name' => 'X', 'level' => 'A1', 'completion_date' => '2026-12-20',
            'certificate_number' => 'LGL-A1-2026-051', 'issued_by' => $admin->id, 'issued_at' => now(),
            'revoked_at' => now(), 'revoked_by' => $admin->id, 'revoke_reason' => 'result correction']);

        $fail = $this->marksFor($exam, 20);
        $fail[$exam->sections->first()->id] = 5;
        $svc->saveStudentResult($exam, $student->id, $fail, $admin);

        $this->assertFalse($result->fresh()->overall_passed);
    }

    public function test_service_writes_no_result_when_marks_are_out_of_range(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch();
        $exam = $this->examWithSections($batch);
        $student = User::factory()->create(['role' => 'student']);

        $over = $this->marksFor($exam, 20);
        $over[$exam->sections->first()->id] = 999;

        try {
            app(ExamGradingService::class)->saveStudentResult($exam, $student->id, $over, $admin);
            $this->fail('Expected a validation exception.');
        } catch (ValidationException $e) {
            // expected
        }

        $this->assertSame(0, StudentExamResult::count());
        $this->assertSame(0, StudentExamSectionMark::count());
    }

    public function test_service_requires_a_mark_for_every_section(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch();
        $exam = $this->examWithSections($batch);
        $student = User::factory()->create(['role' => 'student']);

        $partial = $this->marksFor($exam, 20);
        unset($partial[$exam->sections->last()->id]); // drop one section

        $this->expectException(ValidationException::class);
        app(ExamGradingService::class)->saveStudentResult($exam, $student->id, $partial, $admin);
    }

    public function test_blocked_edit_leaves_section_marks_unchanged(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch();
        $exam = $this->examWithSections($batch);
        $student = User::factory()->create(['role' => 'student']);
        $svc = app(ExamGradingService::class);

        $result = $svc->saveStudentResult($exam, $student->id, $this->marksFor($exam, 20), $admin);
        StudentCertificate::create(['student_id' => $student->id, 'student_exam_result_id' => $result->id,
            'student_name' => 'X', 'level' => 'A1', 'completion_date' => '2026-12-20',
            'certificate_number' => 'LGL-A1-2026-099', 'issued_by' => $admin->id, 'issued_at' => now()]);

        $first = $exam->sections->first()->id;
        $fail = $this->marksFor($exam, 20);
        $fail[$first] = 5;

        try {
            $svc->saveStudentResult($exam, $student->id, $fail, $admin);
            $this->fail('Expected a validation exception.');
        } catch (ValidationException $e) {
            // expected
        }

        $mark = $result->fresh()->sectionMarks()->where('exam_section_id', $first)->first();
        $this->assertSame('20.00', $mark->marks_obtained);
        $this->assertTrue($mark->passed);
    }

    private function enroll(Batch $batch, User $student): Enrollment
    {
        return Enrollment::create(['student_id' => $student->id, 'batch_id' => $batch->id,
            'enrollment_date' => '2026-10-01', 'total_fee' => 30000, 'status' => 'active']);
    }

    public function test_admin_creates_an_exam_with_section_marks(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch();

        $this->actingAs($admin)->post('/exams', [
            'batch_id' => $batch->id, 'name' => 'A1 Final', 'type' => 'final', 'exam_date' => '2026-12-20',
            'sections' => [
                ['name' => 'Hören', 'max_marks' => 25, 'passing_marks' => 15],
                ['name' => 'Lesen', 'max_marks' => 25, 'passing_marks' => 15],
                ['name' => 'Schreiben', 'max_marks' => 30, 'passing_marks' => 18],
                ['name' => 'Sprechen', 'max_marks' => 20, 'passing_marks' => 12],
            ],
        ])->assertRedirect();

        $exam = BatchExam::sole();
        $this->assertSame(4, $exam->sections()->count());
        $this->assertSame('30.00', $exam->sections()->where('name', 'Schreiben')->value('max_marks'));
    }

    public function test_listening_test_grades_only_selected_skill_and_cannot_issue_a_certificate(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $student = User::factory()->create(['role' => 'student']);
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch($teacher);
        $this->enroll($batch, $student);
        $data = $this->creationPayload($batch);
        $data['sections'] = [$data['sections'][0]];
        $this->actingAs($teacher)->post('/exams', $data)->assertSessionHasErrors('sections');
        $data['type'] = 'class_test';
        $data['name'] = 'Listening practice';
        $this->post('/exams', ['sections' => []] + $data)->assertSessionHasErrors('sections');
        $this->post('/exams', $data)->assertSessionHasNoErrors();
        $exam = BatchExam::sole();
        $this->assertSame(BatchExam::SECTIONS[0], $exam->sections()->sole()->name);
        $this->get(route('exams.show', $exam))->assertOk()->assertSee('Class Test')->assertSee($student->student_id)->assertDontSee('Schreiben');
        $this->post(route('exams.results.store', $exam), ['student_id' => $student->id,
            'marks' => $this->marksFor($exam, 18)])->assertSessionHasNoErrors();
        $result = StudentExamResult::sole();
        $this->assertTrue($result->overall_passed);
        $this->actingAs($student)->get('/student/results')->assertOk()->assertSee('Listening practice')->assertSee('18 / 25')->assertDontSee('Schreiben');
        $this->actingAs($admin)->get(route('exams.show', $exam))->assertOk()->assertDontSee('Issue certificate');
        $this->post('/certificates', ['student_id' => $student->id, 'student_exam_result_id' => $result->id,
            'student_name' => $student->name, 'level' => 'A1', 'completion_date' => today()->toDateString()])
            ->assertSessionHasErrors('student_exam_result_id');
        $this->put(route('exams.update', $exam), $this->creationPayload($batch))->assertSessionHasErrors('sections');
        $this->assertDatabaseCount('student_certificates', 0);
    }

    public function test_ungraded_exam_can_be_reduced_to_a_single_retake_section(): void
    {
        $batch = $this->batch();
        $exam = $this->examWithSections($batch);
        $data = $this->creationPayload($batch);
        $data['type'] = 'retake';
        $data['sections'] = [3 => $data['sections'][3]];
        $this->actingAs(User::factory()->create(['role' => 'admin']))->put(route('exams.update', $exam), $data)->assertSessionHasNoErrors();
        $this->assertSame('Sprechen', $exam->sections()->sole()->name);
        $this->get(route('exams.edit', $exam))->assertOk()->assertSee('data-exam-skill', false);
    }

    public function test_private_audio_and_papers_are_released_individually_to_the_correct_batch(): void
    {
        Storage::fake('local');
        $teacher = User::factory()->create(['role' => 'teacher']);
        $other = User::factory()->create(['role' => 'teacher']);
        $student = User::factory()->create(['role' => 'student']);
        $outsider = User::factory()->create(['role' => 'student']);
        $batch = $this->batch($teacher);
        $enrollment = $this->enroll($batch, $student);
        $foreign = $this->batch($other);
        $this->enroll($foreign, $outsider);
        $this->actingAs($teacher)->post('/exams', $this->creationPayload($batch) + ['materials' => [
            'audio' => [UploadedFile::fake()->create('listen.mp3', 40, 'audio/mpeg')],
            'key' => [UploadedFile::fake()->create('secret-key.pdf', 10, 'application/pdf')],
        ]])->assertSessionHasNoErrors();
        $exam = BatchExam::sole();
        $audio = $exam->materials()->where('category', 'audio')->sole();
        $key = $exam->materials()->where('category', 'key')->sole();
        $url = route('exams.materials.file', $audio);
        $visibility = route('exams.materials.visibility', $audio);
        Storage::disk('local')->assertExists($audio->path);
        $this->get(route('exams.show', $exam))->assertOk()->assertSee('secret-key.pdf')->assertSee('<audio', false);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'audio/mpeg');
        $this->actingAs($student)->get('/student/results')->assertOk()->assertDontSee('listen.mp3')->assertDontSee('secret-key.pdf');
        $this->get($url)->assertForbidden();
        $this->patch($visibility, ['release' => 1])->assertForbidden();
        $this->actingAs($other)->get($url)->assertForbidden();
        $this->patch($visibility, ['release' => 1])->assertForbidden();
        $this->post(route('exams.materials.store', $exam), ['materials' => ['paper' => [
            UploadedFile::fake()->create('other.pdf', 10, 'application/pdf')]]])->assertForbidden();
        $this->actingAs($teacher)->patch($visibility, ['release' => 1])->assertSessionHasNoErrors();
        $this->actingAs($outsider)->get($url)->assertForbidden();
        $this->actingAs($student)->get('/student/results')->assertOk()->assertSee('listen.mp3')->assertDontSee('secret-key.pdf');
        $this->get($url.'?download=1')->assertDownload('listen.mp3');
        $this->get(route('exams.materials.file', $key))->assertForbidden();
        app(ExamGradingService::class)->saveStudentResult($exam, $student->id, $this->marksFor($exam, 20), $teacher);
        $this->get('/student/results')->assertOk()->assertSee('listen.mp3')->assertDontSee('secret-key.pdf');
        $enrollment->update(['status' => 'dropped']);
        $this->get($url)->assertForbidden();
        $this->get('/student/results')->assertDontSee('listen.mp3');
        $enrollment->update(['status' => 'completed']);
        $this->get($url)->assertOk();
        $this->actingAs($teacher)->patch($visibility, ['release' => 0])->assertSessionHasNoErrors();
        $this->actingAs($student)->get($url)->assertForbidden();
    }

    public function test_wav_player_supports_seeking_and_checks_the_current_teacher(): void
    {
        Storage::fake('local');
        $teacher = User::factory()->create(['role' => 'teacher']);
        $replacement = User::factory()->create(['role' => 'teacher']);
        $batch = $this->batch($teacher);
        $exam = $this->examWithSections($batch);
        $wav = 'RIFF'.pack('V', 836).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8).'data'.pack('V', 800).str_repeat(chr(128), 800);
        $this->actingAs($teacher)->post(route('exams.materials.store', $exam), ['materials' => ['audio' => [
            UploadedFile::fake()->createWithContent('listening.wav', $wav)]]])->assertSessionHasNoErrors();
        $url = route('exams.materials.file', $exam->materials()->sole());
        $this->get($url, ['Range' => 'bytes=0-43'])->assertStatus(206)->assertHeader('Content-Range', 'bytes 0-43/844');
        $batch->update(['teacher_id' => $replacement->id]);
        $this->get($url)->assertForbidden();
        $this->actingAs($replacement)->get($url)->assertOk();
    }

    public function test_exam_file_validation_blocks_invalid_audio_and_batch_changes_with_materials(): void
    {
        Storage::fake('local');
        $batch = $this->batch();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->post('/exams', $this->creationPayload($batch) + [
            'materials' => ['audio' => [UploadedFile::fake()->create('script.mp3', 5, 'text/plain')]],
        ])->assertSessionHasErrors('materials.audio.0');
        $this->assertDatabaseCount('batch_exams', 0);
        $exam = $this->examWithSections($batch);
        $this->post(route('exams.materials.store', $exam), ['materials' => ['paper' => [
            UploadedFile::fake()->create('paper.pdf', 10, 'application/pdf')]]])->assertSessionHasNoErrors();
        $this->put(route('exams.update', $exam), $this->creationPayload($this->batch()))->assertSessionHasErrors('batch_id');
        $this->assertSame($batch->id, $exam->fresh()->batch_id);
    }

    private function creationPayload(Batch $batch): array
    {
        return ['batch_id' => $batch->id, 'name' => 'Teacher A1 Final', 'type' => 'final',
            'exam_date' => '2026-12-20',
            'sections' => collect(BatchExam::SECTIONS)->map(fn ($name) => [
                'name' => $name, 'max_marks' => 25, 'passing_marks' => 15,
            ])->all()];
    }

    public function test_teacher_creates_exam_for_assigned_batch_and_only_its_students_are_notified(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch($teacher);
        $batch->update(['name' => 'Assigned batch']);
        $foreign = $this->batch();
        $foreign->update(['name' => 'Private foreign batch']);
        $student = User::factory()->create(['role' => 'student']);
        $outsider = User::factory()->create(['role' => 'student']);
        $this->enroll($batch, $student);
        $this->enroll($foreign, $outsider);

        $this->actingAs($teacher)->get('/exams')->assertOk()->assertSee('href="'.route('exams.create').'"', false);
        $this->get('/exams/create')->assertOk()->assertSee('Assigned batch')->assertDontSee('Private foreign batch')
            ->assertViewHas('batches', fn ($rows) => $rows->modelKeys() === [$batch->id]);
        $this->post('/exams', $this->creationPayload($batch))->assertSessionHasNoErrors()->assertRedirect();
        $exam = BatchExam::sole();
        $this->assertSame($batch->id, $exam->batch_id);
        $this->assertSame(BatchExam::SECTIONS, $exam->sections->pluck('name')->all());
        $this->assertSame('scheduled', $exam->status);
        $this->assertSame('25.00', $exam->sections->first()->max_marks);
        $this->assertSame('15.00', $exam->sections->first()->passing_marks);
        $this->assertSame(route('student.results'), $student->notifications()->sole()->data['url']);
        $this->assertSame(0, $outsider->notifications()->count());
        $this->assertSame('Exam created', $admin->notifications()->sole()->data['title']);
        $this->get(route('exams.show', $exam))->assertOk()->assertDontSee('Edit exam');
        $this->get(route('exams.edit', $exam))->assertForbidden();
        $this->put(route('exams.update', $exam), $this->creationPayload($batch))->assertForbidden();
    }

    public function test_teacher_cannot_create_exam_in_another_teachers_batch_or_spoof_assignment(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $foreign = $this->batch();
        $payload = $this->creationPayload($foreign) + ['teacher_id' => $teacher->id];
        $this->actingAs($teacher)->post('/exams', $payload)->assertSessionHasErrors('batch_id');
        $this->assertSame(0, BatchExam::count());
        $this->assertSame(0, DB::table('exam_sections')->count());
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_teacher_creation_rechecks_assignment_after_validation(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $other = User::factory()->create(['role' => 'teacher']);
        $batch = $this->batch($teacher);
        $reassigned = false;
        DB::listen(function ($query) use (&$reassigned, $batch, $other) {
            if (! $reassigned && str_contains($query->sql, 'count(*) as aggregate') && str_contains($query->sql, 'batches')) {
                $reassigned = true;
                $batch->update(['teacher_id' => $other->id]);
            }
        });
        $this->actingAs($teacher)->post('/exams', $this->creationPayload($batch))->assertForbidden();
        $this->assertTrue($reassigned);
        $this->assertSame(0, BatchExam::count());
    }

    public function test_teacher_without_assigned_batches_gets_an_empty_create_form(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $foreign = $this->batch();
        $foreign->update(['name' => 'Private other batch']);
        $this->actingAs($teacher)->get('/exams/create')->assertOk()
            ->assertSee('No assigned batches available')->assertDontSee('Private other batch')
            ->assertViewHas('batches', fn ($rows) => $rows->isEmpty());
    }

    public function test_teacher_exam_creation_still_requires_the_exams_module_and_students_are_denied(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $batch = $this->batch($teacher);
        RolePermission::create(['role' => 'teacher', 'module' => 'exams', 'action' => 'view', 'allowed' => false]);
        $this->actingAs($teacher)->get('/exams/create')->assertForbidden();
        $this->post('/exams', $this->creationPayload($batch))->assertForbidden();
        foreach (['student', 'staff'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->get('/exams/create')->assertForbidden();
            $this->post('/exams', $this->creationPayload($batch))->assertForbidden();
        }
        $this->assertSame(0, BatchExam::count());
    }

    public function test_teacher_grades_own_batch_but_not_another(): void
    {
        $owner = User::factory()->create(['role' => 'teacher']);
        $other = User::factory()->create(['role' => 'teacher']);
        $batch = $this->batch($owner);
        $exam = $this->examWithSections($batch);
        $student = User::factory()->create(['role' => 'student']);
        $this->enroll($batch, $student);

        $payload = ['student_id' => $student->id, 'marks' => $this->marksFor($exam, 20)];

        $this->actingAs($other)->post("/exams/{$exam->id}/results", $payload)->assertForbidden();
        $this->actingAs($owner)->post("/exams/{$exam->id}/results", $payload)->assertRedirect();
        $this->assertTrue(StudentExamResult::sole()->overall_passed);
    }

    public function test_only_batch_enrollees_can_be_graded(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch();
        $exam = $this->examWithSections($batch);
        $outsider = User::factory()->create(['role' => 'student']);

        $this->actingAs($admin)->post("/exams/{$exam->id}/results",
            ['student_id' => $outsider->id, 'marks' => $this->marksFor($exam, 20)])
            ->assertSessionHasErrors('student_id');
        $this->assertSame(0, StudentExamResult::count());
    }

    public function test_show_is_forbidden_for_another_teacher(): void
    {
        $owner = User::factory()->create(['role' => 'teacher']);
        $other = User::factory()->create(['role' => 'teacher']);
        $batch = $this->batch($owner);
        $exam = $this->examWithSections($batch);

        $this->actingAs($other)->get("/exams/{$exam->id}")->assertForbidden();
        $this->actingAs($owner)->get("/exams/{$exam->id}")->assertOk();
    }

    public function test_passing_marks_cannot_exceed_max_marks(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch();

        $this->actingAs($admin)->post('/exams', [
            'batch_id' => $batch->id, 'name' => 'Bad', 'type' => 'final', 'exam_date' => '2026-12-20',
            'sections' => [
                ['name' => 'Hören', 'max_marks' => 20, 'passing_marks' => 25],
                ['name' => 'Lesen', 'max_marks' => 25, 'passing_marks' => 15],
                ['name' => 'Schreiben', 'max_marks' => 25, 'passing_marks' => 15],
                ['name' => 'Sprechen', 'max_marks' => 25, 'passing_marks' => 15],
            ],
        ])->assertSessionHasErrors('sections.0.passing_marks');
        $this->assertSame(0, BatchExam::count());
    }

    public function test_duplicate_section_names_are_rejected(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch();

        $this->actingAs($admin)->post('/exams', [
            'batch_id' => $batch->id, 'name' => 'Dup', 'type' => 'final', 'exam_date' => '2026-12-20',
            'sections' => [
                ['name' => 'Hören', 'max_marks' => 25, 'passing_marks' => 15],
                ['name' => 'Hören', 'max_marks' => 25, 'passing_marks' => 15],
                ['name' => 'Schreiben', 'max_marks' => 25, 'passing_marks' => 15],
                ['name' => 'Sprechen', 'max_marks' => 25, 'passing_marks' => 15],
            ],
        ])->assertSessionHasErrors('sections.0.name');
        $this->assertSame(0, BatchExam::count());
    }

    public function test_structural_edits_are_locked_once_results_exist(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch();
        $exam = $this->examWithSections($batch);
        $student = User::factory()->create(['role' => 'student']);
        $this->enroll($batch, $student);
        app(ExamGradingService::class)->saveStudentResult($exam, $student->id, $this->marksFor($exam, 20), $admin);

        $otherBatch = $this->batch();
        $keep = $exam->sections->map(fn ($s) => ['name' => $s->name,
            'max_marks' => $s->max_marks, 'passing_marks' => $s->passing_marks])->all();
        $changed = $exam->sections->map(fn ($s) => ['name' => $s->name,
            'max_marks' => $s->name === 'Hören' ? 50 : $s->max_marks, 'passing_marks' => $s->passing_marks])->all();

        // Section-marks change after results exist is rejected.
        $this->actingAs($admin)->put("/exams/{$exam->id}", [
            'batch_id' => $batch->id, 'name' => 'A1 Final', 'type' => 'final', 'exam_date' => '2026-12-20',
            'sections' => $changed,
        ])->assertSessionHasErrors('sections');

        // Batch change after results exist is rejected.
        $this->actingAs($admin)->put("/exams/{$exam->id}", [
            'batch_id' => $otherBatch->id, 'name' => 'A1 Final', 'type' => 'final', 'exam_date' => '2026-12-20',
            'sections' => $keep,
        ])->assertSessionHasErrors('batch_id');

        // Name/date-only edit is allowed.
        $this->actingAs($admin)->put("/exams/{$exam->id}", [
            'batch_id' => $batch->id, 'name' => 'A1 Final (renamed)', 'type' => 'final', 'exam_date' => '2026-12-22',
            'sections' => $keep,
        ])->assertRedirect();
        $this->assertSame('A1 Final (renamed)', $exam->fresh()->name);
    }

    public function test_withdrawn_enrollee_cannot_be_graded(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch();
        $exam = $this->examWithSections($batch);
        $student = User::factory()->create(['role' => 'student']);
        Enrollment::create(['student_id' => $student->id, 'batch_id' => $batch->id,
            'enrollment_date' => '2026-10-01', 'total_fee' => 30000, 'status' => 'withdrawn']);

        $this->actingAs($admin)->post("/exams/{$exam->id}/results",
            ['student_id' => $student->id, 'marks' => $this->marksFor($exam, 20)])
            ->assertSessionHasErrors('student_id');
        $this->assertSame(0, StudentExamResult::count());
    }

    public function test_show_lists_enrollees_with_a_marks_grid_and_pass_state(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch();
        $exam = $this->examWithSections($batch);
        $student = User::factory()->create(['role' => 'student', 'name' => 'Sara Khan']);
        $this->enroll($batch, $student);
        app(ExamGradingService::class)->saveStudentResult($exam, $student->id, $this->marksFor($exam, 20), $admin);

        $this->actingAs($admin)->get("/exams/{$exam->id}")->assertOk()
            ->assertSee('Sara Khan')
            ->assertSee('Hören')
            ->assertSee('Passed');
    }

    public function test_sidebar_shows_exams_for_admin_and_teacher_not_student(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $teacher = User::factory()->create(['role' => 'teacher']);
        $student = User::factory()->create(['role' => 'student']);

        $this->actingAs($admin)->get('/exams')->assertOk()->assertSee('href="'.route('exams.index').'"', false);
        $this->actingAs($teacher)->get('/exams')->assertOk()->assertSee('href="'.route('exams.index').'"', false);
        $this->actingAs($student)->get('/exams')->assertForbidden();
        $this->get('/student/results')->assertOk()->assertDontSee('href="'.route('exams.index').'"', false);
    }

    public function test_grid_inputs_reference_external_row_forms(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch();
        $exam = $this->examWithSections($batch);
        $student = User::factory()->create(['role' => 'student', 'name' => 'Sara']);
        $this->enroll($batch, $student);

        $html = $this->actingAs($admin)->get("/exams/{$exam->id}")->assertOk()->getContent();

        $this->assertStringContainsString('form="res-'.$student->id.'"', $html);
        $this->assertStringContainsString('id="res-'.$student->id.'"', $html);
    }

    public function test_issue_certificate_button_shows_for_a_passed_result(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch();
        $exam = $this->examWithSections($batch);
        $student = User::factory()->create(['role' => 'student', 'name' => 'Sara']);
        $this->enroll($batch, $student);
        app(ExamGradingService::class)->saveStudentResult($exam, $student->id, $this->marksFor($exam, 20), $admin);

        $this->actingAs($admin)->get("/exams/{$exam->id}")->assertOk()
            ->assertSee('Issue certificate')
            ->assertSee(route('certificates.index', ['result' => StudentExamResult::sole()->id]), false);
    }

    public function test_own_batch_teacher_can_view_the_grid(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $batch = $this->batch($teacher);
        $exam = $this->examWithSections($batch);
        $student = User::factory()->create(['role' => 'student', 'name' => 'Sara']);
        $this->enroll($batch, $student);

        $this->actingAs($teacher)->get("/exams/{$exam->id}")->assertOk()->assertSee('Sara');
    }

    public function test_student_sees_own_results_only(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch();
        $exam = $this->examWithSections($batch);
        $mine = User::factory()->create(['role' => 'student', 'name' => 'Mine']);
        $other = User::factory()->create(['role' => 'student', 'name' => 'Other']);
        $this->enroll($batch, $mine);
        $this->enroll($batch, $other);
        $svc = app(ExamGradingService::class);
        $svc->saveStudentResult($exam, $mine->id, $this->marksFor($exam, 20), $admin);
        $svc->saveStudentResult($exam, $other->id, $this->marksFor($exam, 5), $admin);

        $response = $this->actingAs($mine)->get('/student/results')->assertOk()
            ->assertSee($exam->name)
            ->assertSee('Passed')
            ->assertDontSee('<span class="badge bg-danger">Failed</span>', false);

        $response->assertViewHas('results', fn ($results) => $results->count() === 1
            && $results->first()->student_id === $mine->id);
    }

    public function test_teacher_and_admin_cannot_open_student_results(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($teacher)->get('/student/results')->assertForbidden();
        $this->actingAs($admin)->get('/student/results')->assertForbidden();
    }

    public function test_section_marks_cannot_exceed_the_column_limit(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = $this->batch();

        $this->actingAs($admin)->post('/exams', [
            'batch_id' => $batch->id, 'name' => 'Big', 'type' => 'final', 'exam_date' => '2026-12-20',
            'sections' => [
                ['name' => 'Hören', 'max_marks' => 100000, 'passing_marks' => 15],
                ['name' => 'Lesen', 'max_marks' => 25, 'passing_marks' => 15],
                ['name' => 'Schreiben', 'max_marks' => 25, 'passing_marks' => 15],
                ['name' => 'Sprechen', 'max_marks' => 25, 'passing_marks' => 15],
            ],
        ])->assertSessionHasErrors('sections.0.max_marks');
        $this->assertSame(0, BatchExam::count());
    }
}
