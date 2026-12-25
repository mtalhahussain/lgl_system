<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Batch;
use App\Models\ClassSession;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\AttendanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class OnlineSelfAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Batch $batch;

    private ClassSession $session;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-10 08:55:00', config('app.timezone')));
        $this->student = User::factory()->create(['role' => 'student', 'is_active' => true]);
        $course = Course::create(['name' => 'German A1', 'level' => 'A1', 'total_fee' => 30000, 'teacher_per_student_amount' => 0, 'duration_weeks' => 8]);
        $teacher = User::factory()->create(['role' => 'teacher', 'is_active' => true]);
        $this->batch = Batch::create(['name' => 'A1 Online', 'course_id' => $course->id, 'teacher_id' => $teacher->id,
            'start_date' => '2026-10-01', 'end_date' => '2026-12-31', 'status' => 'ongoing', 'max_students' => 20, 'meeting_platform' => 'zoom', 'meeting_link' => 'https://zoom.us/j/123']);
        Enrollment::create(['student_id' => $this->student->id, 'batch_id' => $this->batch->id, 'enrollment_date' => '2026-10-01', 'total_fee' => 30000, 'status' => 'active']);
        $this->session = ClassSession::create(['batch_id' => $this->batch->id, 'session_date' => '2026-11-10', 'start_time' => '09:00', 'end_time' => '11:00', 'topic' => 'Greetings', 'status' => 'ongoing', 'teaching_started_at' => '2026-11-10 08:45:00']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_window_state_present_late_and_closed(): void
    {
        // 08:55 is inside [08:45, 09:10] -> present
        $this->assertSame(['open' => true, 'status' => 'present'], collect($this->session->selfJoinState())->only(['open', 'status'])->all());

        Carbon::setTestNow(Carbon::parse('2026-11-10 09:30:00', config('app.timezone')));
        $this->assertSame('late', $this->session->selfJoinState()['status']);

        Carbon::setTestNow(Carbon::parse('2026-11-10 08:40:00', config('app.timezone')));
        $this->assertFalse($this->session->selfJoinState()['open']);

        Carbon::setTestNow(Carbon::parse('2026-11-10 11:05:00', config('app.timezone')));
        $this->assertTrue($this->session->selfJoinState()['open']);
    }

    public function test_join_waits_for_teacher_and_timetable_has_no_raw_meeting_bypass(): void
    {
        $this->session->update(['status' => 'scheduled', 'teaching_started_at' => null]);
        $this->assertFalse($this->session->fresh()->selfJoinState()['open']);
        $this->actingAs($this->student)->get(route('student.timetable'))->assertOk()
            ->assertSee('bg-warning text-dark">Waiting for the teacher', false)->assertDontSee('https://zoom.us/j/123', false);
        $this->post(route('student.session.join', $this->session))->assertRedirect();
        $this->assertDatabaseCount('attendances', 0);
    }

    public function test_actual_start_allows_early_join_and_late_finish_and_end_blocks_join(): void
    {
        $teacher = User::findOrFail($this->batch->teacher_id);
        $this->session->update(['status' => 'scheduled', 'teaching_started_at' => null]);
        Carbon::setTestNow(Carbon::parse('2026-11-10 07:30:00', config('app.timezone')));
        $this->actingAs($teacher)->get(route('class-sessions.show', $this->session))->assertOk()->assertSee('target="_blank"', false);
        $this->post(route('class-sessions.start', $this->session))->assertRedirect('https://zoom.us/j/123');
        $this->assertTrue($this->session->fresh()->selfJoinState()['open']);
        $this->assertSame('present', $this->session->fresh()->selfJoinState()['status']);
        Carbon::setTestNow(Carbon::parse('2026-11-10 11:45:00', config('app.timezone')));
        $this->actingAs($this->student)->get(route('student.timetable'))->assertOk()->assertSee('Live')->assertSee('target="_blank"', false);
        $this->post(route('student.session.join', $this->session))->assertRedirect('https://zoom.us/j/123');
        $this->actingAs($teacher)->post(route('class-sessions.end', $this->session))->assertRedirect();
        $this->assertFalse($this->session->fresh()->selfJoinState()['open']);
        $this->actingAs($this->student)->get(route('student.timetable'))->assertOk()
            ->assertSee('bg-danger">Class ended.', false)->assertDontSee('https://zoom.us/j/123', false);
        $this->assertSame('09:00', $this->session->fresh()->getRawOriginal('start_time'));
        $this->assertSame('11:00', $this->session->fresh()->getRawOriginal('end_time'));
    }

    public function test_online_live_class_survives_attendance_marking_and_midnight(): void
    {
        $teacher = User::findOrFail($this->batch->teacher_id);
        $this->actingAs($teacher);
        app(AttendanceService::class)->markBulkAttendance($this->session->id,
            [['student_id' => $this->student->id, 'status' => 'present']]);
        $this->assertSame('ongoing', $this->session->fresh()->status);
        Carbon::setTestNow(Carbon::parse('2026-11-11 00:05:00', config('app.timezone')));
        $this->assertTrue($this->session->fresh()->selfJoinState()['open']);
        $this->actingAs($this->student)->get(route('student.timetable'))->assertOk()->assertSee('Greetings')->assertSee('Live');
    }

    public function test_late_teacher_start_uses_actual_start_for_student_grace_period(): void
    {
        $this->session->update(['teaching_started_at' => '2026-11-10 10:00:00']);
        Carbon::setTestNow(Carbon::parse('2026-11-10 10:05:00', config('app.timezone')));
        $this->assertSame('present', $this->session->fresh()->selfJoinState()['status']);
        Carbon::setTestNow(Carbon::parse('2026-11-10 10:11:00', config('app.timezone')));
        $this->assertSame('late', $this->session->fresh()->selfJoinState()['status']);
    }

    public function test_online_start_requires_meeting_and_other_teacher_cannot_control_class(): void
    {
        $this->session->update(['status' => 'scheduled', 'teaching_started_at' => null]);
        $this->batch->update(['meeting_link' => null]);
        $teacher = User::findOrFail($this->batch->teacher_id);
        $this->actingAs($teacher)->post(route('class-sessions.start', $this->session))->assertRedirect()->assertSessionHas('error');
        $this->assertNull($this->session->fresh()->teaching_started_at);
        $other = User::factory()->create(['role' => 'teacher', 'is_active' => true]);
        $this->actingAs($other)->post(route('class-sessions.start', $this->session))->assertForbidden();
        $this->post(route('class-sessions.end', $this->session))->assertForbidden();
    }

    public function test_self_mark_present_persists_source_and_audit(): void
    {
        $result = app(AttendanceService::class)->selfMarkOnline($this->session, $this->student);

        $this->assertSame('present', $result['status']);
        $row = Attendance::where('class_session_id', $this->session->id)->where('student_id', $this->student->id)->sole();
        $this->assertSame('present', $row->status);
        $this->assertSame('self_online', $row->source);
        $this->assertNotNull($row->check_in_time);
        // Session is not completed by a self-mark.
        $this->assertSame('ongoing', $this->session->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'attendance.self_marked', 'actor_id' => $this->student->id]);
    }

    public function test_self_mark_late_after_grace(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 09:30:00', config('app.timezone')));
        $result = app(AttendanceService::class)->selfMarkOnline($this->session, $this->student);
        $this->assertSame('late', $result['status']);
    }

    public function test_self_mark_blocked_before_window(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 08:40:00', config('app.timezone')));
        $this->expectException(ValidationException::class);
        app(AttendanceService::class)->selfMarkOnline($this->session, $this->student);
    }

    public function test_self_mark_blocked_for_non_online_batch(): void
    {
        $this->batch->update(['meeting_platform' => 'in_person']);
        $this->expectException(ValidationException::class);
        app(AttendanceService::class)->selfMarkOnline($this->session->fresh(), $this->student);
    }

    public function test_self_mark_blocked_for_non_enrolled_student(): void
    {
        $other = User::factory()->create(['role' => 'student', 'is_active' => true]);
        $this->expectException(ValidationException::class);
        app(AttendanceService::class)->selfMarkOnline($this->session, $other);
    }

    public function test_self_mark_is_idempotent_and_never_overwrites(): void
    {
        // Teacher already marked the student absent.
        Attendance::create(['class_session_id' => $this->session->id, 'student_id' => $this->student->id, 'status' => 'absent']);
        $result = app(AttendanceService::class)->selfMarkOnline($this->session, $this->student);

        $this->assertTrue($result['already']);
        $this->assertSame(1, Attendance::where('class_session_id', $this->session->id)->where('student_id', $this->student->id)->count());
        $this->assertSame('absent', Attendance::where('class_session_id', $this->session->id)->where('student_id', $this->student->id)->sole()->status);
    }

    public function test_self_mark_forbidden_for_inactive_student(): void
    {
        $this->student->update(['is_active' => false]);
        $this->expectException(HttpException::class);
        app(AttendanceService::class)->selfMarkOnline($this->session, $this->student->fresh());
    }

    public function test_join_route_marks_present_and_redirects_to_meeting(): void
    {
        $response = $this->actingAs($this->student)->post(route('student.session.join', $this->session));

        $response->assertRedirect('https://zoom.us/j/123');
        $this->assertDatabaseHas('attendances', ['class_session_id' => $this->session->id, 'student_id' => $this->student->id, 'status' => 'present', 'source' => 'self_online']);
    }

    public function test_join_route_out_of_window_redirects_back_with_error_and_no_record(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 08:40:00', config('app.timezone')));
        $response = $this->actingAs($this->student)->from(route('student.timetable'))->post(route('student.session.join', $this->session));

        $response->assertRedirect(route('student.timetable'));
        $response->assertSessionHas('error');
        $this->assertDatabaseMissing('attendances', ['class_session_id' => $this->session->id, 'student_id' => $this->student->id]);
    }

    public function test_join_route_rejects_teacher_role(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher', 'is_active' => true]);
        $this->actingAs($teacher)->post(route('student.session.join', $this->session))->assertForbidden();
    }

    public function test_teacher_can_override_a_self_marked_row(): void
    {
        app(AttendanceService::class)->selfMarkOnline($this->session, $this->student);
        $teacher = $this->session->batch->teacher;

        $this->actingAs($teacher);
        app(AttendanceService::class)->markBulkAttendance(
            $this->session->id,
            [['student_id' => $this->student->id, 'status' => 'absent']],
            'Student was not actually present in the meeting.'
        );

        $row = Attendance::where('class_session_id', $this->session->id)->where('student_id', $this->student->id)->sole();
        $this->assertSame('absent', $row->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'attendance.corrected']);
    }

    public function test_live_join_is_on_the_enrolled_students_dashboard_and_timetable(): void
    {
        $join = route('student.session.join', $this->session);
        $other = User::factory()->create(['role' => 'student', 'is_active' => true]);
        foreach (['student.dashboard', 'student.timetable'] as $page) {
            $response = $this->actingAs($this->student)->get(route($page))->assertOk()
                ->assertDontSee('Class Sessions')->assertSee($join, false)->assertSee('Join Class')->assertSee('data-online-refresh', false)
                ->assertDontSee('https://zoom.us/j/123', false);
            if ($page === 'student.dashboard') {
                $response->assertDontSee('>My fees and receipts</a>', false)
                    ->assertDontSee('>My attendance</a>', false);
            }

            $this->actingAs($other)->get(route($page))->assertOk()
                ->assertDontSee($join, false)->assertDontSee('Greetings');
        }
    }

    public function test_timetable_shows_join_class_button_for_online_session_in_window(): void
    {
        $response = $this->actingAs($this->student)->get(route('student.timetable'));
        $response->assertOk();
        $response->assertSee(route('student.session.join', $this->session), false);
        $response->assertSee('Join Class');
    }

    public function test_timetable_still_shows_join_button_once_class_is_ongoing(): void
    {
        // A teacher starting the class flips it to 'ongoing'; the student must still see Join Class.
        $this->session->update(['status' => 'ongoing']);

        $response = $this->actingAs($this->student)->get(route('student.timetable'));
        $response->assertOk();
        $response->assertSee(route('student.session.join', $this->session), false);
        $response->assertSee('Join Class');
    }

    private function enrolStudent(array $enrollment = [], array $user = []): User
    {
        $student = User::factory()->create($user + ['role' => 'student', 'is_active' => true]);
        Enrollment::create($enrollment + ['student_id' => $student->id, 'batch_id' => $this->batch->id,
            'enrollment_date' => '2026-10-01', 'total_fee' => 30000, 'status' => 'active']);

        return $student;
    }

    public function test_ending_online_class_marks_only_unrecorded_eligible_students_absent(): void
    {
        $missing = $this->enrolStudent();
        $excused = $this->enrolStudent();
        $late = $this->enrolStudent();
        $futureJoiner = $this->enrolStudent(['enrollment_date' => '2026-11-20']);
        $dropped = $this->enrolStudent(['status' => 'dropped', 'dropout_date' => '2026-11-01']);
        $inactive = $this->enrolStudent([], ['is_active' => false]);
        app(AttendanceService::class)->selfMarkOnline($this->session, $this->student);
        Attendance::create(['class_session_id' => $this->session->id, 'student_id' => $excused->id, 'status' => 'excused', 'notes' => 'Informed']);
        Attendance::create(['class_session_id' => $this->session->id, 'student_id' => $late->id, 'status' => 'late']);

        $teacher = User::findOrFail($this->batch->teacher_id);
        $this->actingAs($teacher)->get(route('class-sessions.show', $this->session))->assertSee('will be marked Absent');
        $this->post(route('class-sessions.end', $this->session))->assertRedirect()
            ->assertSessionHas('success', 'Class session ended! 1 student who did not join was marked Absent.');

        $statuses = Attendance::where('class_session_id', $this->session->id)->pluck('status', 'student_id');
        $this->assertCount(4, $statuses);
        $this->assertSame('present', $statuses[$this->student->id]);
        $this->assertSame('excused', $statuses[$excused->id]);
        $this->assertSame('late', $statuses[$late->id]);
        $this->assertSame('absent', $statuses[$missing->id]);
        foreach ([$futureJoiner, $dropped, $inactive] as $skipped) {
            $this->assertArrayNotHasKey($skipped->id, $statuses->all());
        }
        $row = Attendance::where('student_id', $missing->id)->sole();
        $this->assertSame('auto_online_end', $row->source);
        $this->assertNull($row->check_in_time);
        $this->assertDatabaseHas('audit_logs', ['action' => 'attendance.auto_absent', 'actor_id' => $teacher->id, 'subject_id' => $row->id]);
        $this->get(route('class-sessions.show', $this->session))->assertOk()->assertSee('Did not join');

        // Ending again changes nothing, and the teacher can still correct the row with a reason.
        $this->post(route('class-sessions.end', $this->session))->assertRedirect();
        $this->assertSame(4, Attendance::count());
        app(AttendanceService::class)->markBulkAttendance($this->session->id,
            [['student_id' => $missing->id, 'status' => 'present']], 'Joined through a direct link.');
        $this->assertSame('present', $row->fresh()->status);
        $this->post(route('class-sessions.end', $this->session))->assertRedirect();
        $this->assertSame('present', $row->fresh()->status);
    }

    public function test_ending_does_not_auto_absent_in_person_or_never_started_classes(): void
    {
        $teacher = User::findOrFail($this->batch->teacher_id);
        // Never started in the portal: students had no chance to join.
        $this->session->update(['status' => 'scheduled', 'teaching_started_at' => null]);
        $this->actingAs($teacher)->get(route('class-sessions.show', $this->session))->assertDontSee('will be marked Absent');
        $this->post(route('class-sessions.end', $this->session))->assertRedirect()->assertSessionHas('success', 'Class session ended!');
        $this->assertDatabaseCount('attendances', 0);

        $this->batch->update(['meeting_platform' => 'in_person']);
        $inPerson = ClassSession::create(['batch_id' => $this->batch->id, 'session_date' => '2026-11-10', 'start_time' => '12:00', 'end_time' => '13:00',
            'topic' => 'Room class', 'status' => 'ongoing', 'teaching_started_at' => '2026-11-10 08:50:00']);
        $this->post(route('class-sessions.end', $inPerson))->assertRedirect();
        $this->assertSame('taken', $inPerson->fresh()->teaching_status);
        $this->assertDatabaseCount('attendances', 0);
    }

    public function test_self_mark_blocked_for_completed_session(): void
    {
        $this->session->update(['status' => 'completed', 'teaching_status' => 'taken', 'teaching_recorded_at' => now()]);

        $this->expectException(ValidationException::class);
        app(AttendanceService::class)->selfMarkOnline($this->session->fresh(), $this->student);
    }
}
