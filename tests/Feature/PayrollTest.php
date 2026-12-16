<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\TeacherDue;
use App\Models\TeacherPayout;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $salaried;

    private User $perStudent;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->salaried = User::factory()->create(['role' => 'teacher', 'is_active' => true, 'salary_type' => 'monthly', 'monthly_salary' => 50000]);
        $this->perStudent = User::factory()->create(['role' => 'teacher', 'is_active' => true, 'salary_type' => 'per_student', 'per_student_amount' => '1500.00']);
        $this->course = Course::create(['name' => 'A1', 'level' => 'A1', 'total_fee' => 10000,
            'teacher_per_student_amount' => 1500, 'duration_weeks' => 12]);
    }

    public function test_teacher_rate_applies_across_batches_and_changes_only_new_dues(): void
    {
        $this->actingAs($this->admin);
        $first = $this->batch($this->perStudent, 'completed');
        $second = $this->batch($this->perStudent, 'completed');
        $this->enroll($first, 'completed');
        $this->enroll($first, 'completed');
        $this->enroll($second, 'completed');
        $this->course->update(['teacher_per_student_amount' => 9999]);
        $this->perStudent->update(['per_student_amount' => '1000.25']);
        $this->post('/payroll/batches', ['batch_id' => $first->id])->assertRedirect();
        $this->post('/payroll/batches', ['batch_id' => $second->id])->assertRedirect();
        $due = TeacherDue::where('batch_id', $first->id)->sole();
        $this->assertSame('2000.50', $due->amount);
        $this->assertSame('1000.25', TeacherDue::where('batch_id', $second->id)->sole()->amount);
        $this->perStudent->update(['per_student_amount' => '1200.50']);
        $third = $this->batch($this->perStudent, 'completed');
        $this->enroll($third, 'completed');
        $this->post('/payroll/batches', ['batch_id' => $third->id])->assertRedirect();
        $this->assertSame('1200.50', TeacherDue::where('batch_id', $third->id)->sole()->rate);
        $this->assertSame(['1000.25', '2000.50'], [$due->fresh()->rate, $due->fresh()->amount]);
        $this->postJson('/payroll/batches', ['batch_id' => $first->id])->assertUnprocessable();
        $this->perStudent->update(['per_student_amount' => null]);
        $missing = $this->batch($this->perStudent, 'completed');
        $this->enroll($missing, 'completed');
        $this->postJson('/payroll/batches', ['batch_id' => $missing->id])
            ->assertUnprocessable()->assertJsonValidationErrors('batch_id');
        $this->assertDatabaseCount('teacher_dues', 3);
    }

    private function batch(User $teacher, string $status = 'ongoing'): Batch
    {
        return Batch::create(['name' => 'Batch '.$teacher->id.$status, 'course_id' => $this->course->id, 'teacher_id' => $teacher->id,
            'start_date' => today()->subMonth(), 'max_students' => 20, 'status' => $status]);
    }

    private function enroll(Batch $batch, string $status): void
    {
        Enrollment::create(['student_id' => User::factory()->create(['role' => 'student'])->id, 'batch_id' => $batch->id,
            'enrollment_date' => today(), 'total_fee' => 10000, 'status' => $status]);
    }

    private function taught(Batch $batch, int $daysAgo): \App\Models\ClassSession
    {
        return \App\Models\ClassSession::create(['batch_id' => $batch->id, 'session_date' => today()->subDays($daysAgo),
            'start_time' => '09:00', 'end_time' => '10:00', 'topic' => 'Speaking', 'status' => 'completed',
            'teaching_status' => 'taken', 'teaching_recorded_by' => $this->admin->id]);
    }

    public function test_completed_student_earns_full_rate_and_withdrawal_counts_only_net_level_payments(): void
    {
        $this->actingAs($this->admin);
        $this->perStudent->update(['per_student_amount' => 5000]);
        $batch = $this->batch($this->perStudent, 'completed');
        $this->enroll($batch, 'completed');
        $this->enroll($batch, 'dropped');
        $this->enroll($batch, 'transferred');
        $batch->enrollments()->update(['paid_amount' => 5000]);
        $withdrawn = $batch->enrollments()->where('status', 'dropped')->sole();
        $withdrawn->update(['discount_amount' => 2000, 'refunded_amount' => 1000, 'dropout_date' => today()]);
        $this->post('/payroll/batches', ['batch_id' => $batch->id])->assertSessionHasNoErrors();
        $due = TeacherDue::sole();
        $this->assertSame('7500.00', $due->amount);
        $this->assertSame(['5000.00', '2500.00'], array_column($due->batch_calculation['lines'], 'amount'));
        $this->get(route('payroll.show', $due))->assertOk()->assertSee('Earnings breakdown')->assertSee($withdrawn->student->name);
        $this->actingAs($this->perStudent)->get(route('payroll.show', $due))->assertOk()->assertDontSee('Earnings breakdown')->assertDontSee($withdrawn->student->name);
        $withdrawn->update(['paid_amount' => 7000]);
        $this->actingAs($this->admin)->postJson("/payroll/dues/{$due->id}/payouts", $this->payload(['amount' => 100]))
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->assertDatabaseCount('teacher_payouts', 0);
    }

    public function test_transfer_splits_classes_and_credits_early_withdrawal_only_to_the_first_teacher(): void
    {
        $this->actingAs($this->admin);
        $this->perStudent->update(['per_student_amount' => 5000]);
        $next = User::factory()->create(['role' => 'teacher', 'is_active' => true, 'salary_type' => 'per_student', 'per_student_amount' => 5000]);
        $batch = $this->batch($this->perStudent);
        $this->enroll($batch, 'completed');
        $this->enroll($batch, 'dropped');
        $batch->enrollments()->update(['enrollment_date' => today()->subDays(10), 'paid_amount' => 5000]);
        $batch->enrollments()->where('status', 'dropped')->update(['dropout_date' => today()->subDays(2)]);
        $this->taught($batch, 5);
        $this->taught($batch, 3);
        $this->post(route('teachers.reassign', $this->perStudent), ['new_teacher_id' => $next->id, 'deactivate' => 1])->assertSessionHasNoErrors();
        $this->taught($batch->refresh(), 0);
        $batch->update(['status' => 'completed']);
        $this->post('/payroll/batches', ['batch_id' => $batch->id])->assertSessionHasNoErrors();
        $first = TeacherDue::whereTeacherId($this->perStudent->id)->sole();
        $second = TeacherDue::whereTeacherId($next->id)->sole();
        $this->assertSame(['3333.33', '2500.00'], array_column($first->batch_calculation['lines'], 'amount'));
        $this->assertSame('5833.33', $first->amount);
        $this->assertSame('1666.67', $second->amount);
        $this->get(route('payroll.show', $first))->assertOk()->assertSee($next->name)->assertSee('2 / 3');
        $this->postJson('/payroll/batches', ['batch_id' => $batch->id])->assertUnprocessable();
        $this->post("/payroll/dues/{$second->id}/payouts", $this->payload(['amount' => '100']))->assertSessionHasNoErrors();
        $this->postJson("/payroll/dues/{$first->id}/void", ['reason' => 'Recalculate batch shares'])->assertUnprocessable();
        $this->assertSame(2, TeacherDue::open()->count());
    }

    public function test_teacher_edit_preserves_previous_classes_and_monthly_replacement_gets_no_extra_due(): void
    {
        $this->actingAs($this->admin);
        $batch = $this->batch($this->perStudent);
        $this->enroll($batch, 'completed');
        $batch->enrollments()->update(['enrollment_date' => today()->subWeek()]);
        $session = $this->taught($batch, 3);
        // Simulate a historical session before attribution was stored.
        \App\Models\ClassSession::whereKey($session->id)->update(['taught_by' => null]);
        $batch->update(['teacher_id' => $this->salaried->id, 'status' => 'completed']);
        AuditLog::create(['action' => 'batch.updated', 'subject_type' => 'batch', 'subject_id' => $batch->id,
            'actor_id' => $this->admin->id, 'changes' => ['before' => ['teacher_id' => $this->perStudent->id], 'after' => ['teacher_id' => $this->salaried->id]]]);
        $this->taught($batch, 0);
        $this->get('/payroll')->assertOk()->assertSee('>'.$batch->name.'</option>', false);
        $this->post('/payroll/batches', ['batch_id' => $batch->id])->assertSessionHasNoErrors();
        $this->assertSame('750.00', TeacherDue::sole()->amount);
        $this->assertSame($this->perStudent->id, TeacherDue::sole()->teacher_id);
    }

    public function test_withdrawal_recalculates_even_when_the_number_of_paid_students_is_unchanged(): void
    {
        $this->actingAs($this->admin);
        $batch = $this->batch($this->perStudent, 'completed');
        $this->enroll($batch, 'active');
        $row = $batch->enrollments()->sole();
        $row->update(['paid_amount' => 5000]);
        $this->post('/payroll/batches', ['batch_id' => $batch->id])->assertSessionHasNoErrors();
        $this->assertSame('1500.00', TeacherDue::sole()->amount);
        $this->patch("/enrollments/{$row->id}/withdraw", ['dropout_reason' => 'Left the course'])->assertSessionMissing('warning');
        $this->assertSame('750.00', TeacherDue::open()->sole()->amount);
        $this->assertSame(1, TeacherDue::whereNotNull('voided_at')->count());
    }

    public function test_reassigned_batch_without_class_records_does_not_guess_the_split(): void
    {
        $this->actingAs($this->admin);
        $batch = $this->batch($this->perStudent);
        $this->enroll($batch, 'completed');
        $this->post(route('teachers.reassign', $this->perStudent), ['new_teacher_id' => $this->salaried->id])->assertSessionHasNoErrors();
        $batch->update(['status' => 'completed']);
        $this->postJson('/payroll/batches', ['batch_id' => $batch->id])->assertUnprocessable()->assertJsonValidationErrors('batch_id');
        $this->assertDatabaseCount('teacher_dues', 0);
    }

    public function test_dated_offboarding_splits_only_at_completion_and_keeps_original_class_records(): void
    {
        $this->actingAs($this->admin);
        $next = User::factory()->create(['role' => 'teacher', 'is_active' => true, 'salary_type' => 'per_student', 'per_student_amount' => 1500]);
        $batch = $this->batch($this->perStudent);
        $upcoming = $this->batch($this->perStudent, 'upcoming');
        $this->enroll($batch, 'active');
        $batch->enrollments()->update(['enrollment_date' => today()->subDays(10)]);
        $this->taught($batch, 6);
        $onDate = $this->taught($batch, 3);
        $today = $this->taught($batch, 0);
        $this->get(route('teachers.show', $this->perStudent))->assertOk()->assertSee('Teacher change effective date');
        $data = ['new_teacher_id' => $next->id, 'deactivate' => 1];
        $this->post(route('teachers.reassign', $this->perStudent), ['effective_date' => today()->addDay()->toDateString()] + $data)
            ->assertSessionHasErrors('effective_date');
        $this->assertSame($this->perStudent->id, $batch->fresh()->teacher_id);
        $this->post(route('teachers.reassign', $this->perStudent), ['effective_date' => today()->subDays(3)->toDateString()] + $data)
            ->assertSessionHasNoErrors();
        $this->assertSame($next->id, $upcoming->fresh()->teacher_id);
        $this->assertSame($this->perStudent->id, $onDate->fresh()->taught_by);
        $this->assertSame($this->perStudent->id, $today->fresh()->taught_by);
        $this->assertDatabaseCount('teacher_dues', 0);
        $this->get(route('batches.show', $batch))->assertOk()->assertSee('Teacher history')->assertSee(today()->subDays(3)->format('d M Y'));
        $this->postJson('/payroll/batches', ['batch_id' => $batch->id])->assertUnprocessable();
        $batch->update(['status' => 'completed']);
        $this->post('/payroll/batches', ['batch_id' => $batch->id])->assertSessionHasNoErrors();
        $this->assertSame('500.00', TeacherDue::whereTeacherId($this->perStudent->id)->sole()->amount);
        $this->assertSame('1000.00', TeacherDue::whereTeacherId($next->id)->sole()->amount);
    }

    public function test_batch_edit_rejects_overlapping_teacher_dates_and_preserves_withdrawal_cutoff(): void
    {
        $this->actingAs($this->admin);
        $next = User::factory()->create(['role' => 'teacher', 'is_active' => true, 'salary_type' => 'per_student', 'per_student_amount' => 1500]);
        $batch = $this->batch($this->perStudent);
        $this->enroll($batch, 'dropped');
        $batch->enrollments()->update(['enrollment_date' => today()->subDays(15), 'dropout_date' => today()->subDays(4), 'paid_amount' => 5000]);
        $this->taught($batch, 10);
        $this->taught($batch, 5);
        $this->taught($batch, 1);
        $data = ['teacher_id' => $next->id, 'course_id' => $batch->course_id, 'original_teacher_id' => $this->perStudent->id,
            'start_date' => $batch->start_date->toDateString(), 'end_date' => today()->addWeek()->toDateString(),
            'effective_date' => today()->subDays(5)->toDateString(), 'max_students' => 20, 'meeting_platform' => 'in_person',
            'schedule' => [['weekday' => 'mon', 'start' => '11:00', 'end' => '12:00']]];
        $this->get(route('batches.edit', $batch))->assertOk()->assertSee('Teacher change effective date');
        $this->put(route('batches.update', $batch), $data)->assertSessionHasNoErrors();
        $this->put(route('batches.update', $batch), $data)->assertSessionHasErrors('teacher_id');
        $this->put(route('batches.update', $batch), ['teacher_id' => $this->perStudent->id, 'original_teacher_id' => $next->id,
            'effective_date' => today()->subDays(6)->toDateString()] + $data)->assertSessionHasErrors('effective_date');
        $this->assertSame($next->id, $batch->fresh()->teacher_id);
        $this->assertDatabaseCount('teacher_dues', 0);
        $batch->update(['status' => 'completed']);
        $this->post('/payroll/batches', ['batch_id' => $batch->id])->assertSessionHasNoErrors();
        $this->assertSame(['375.00', '375.00'], TeacherDue::orderBy('id')->get()->pluck('amount')->all());
    }

    public function test_my_earnings_filters_and_totals_follow_the_teachers_own_batch_dues(): void
    {
        $first = $this->batch($this->perStudent, 'completed');
        $first->update(['name' => 'Morning German']);
        $second = $this->batch($this->perStudent, 'completed');
        $course = $this->course->replicate();
        $course->level = 'A2';
        $course->save();
        $second->update(['name' => 'Evening German', 'course_id' => $course->id]);
        $other = User::factory()->create(['role' => 'teacher', 'is_active' => true, 'salary_type' => 'per_student', 'per_student_amount' => 3000]);
        $foreign = $this->batch($other, 'completed');
        $foreign->update(['name' => 'Other private batch']);
        $this->actingAs($this->admin);
        foreach ([$first, $second, $foreign] as $batch) {
            $this->enroll($batch, 'completed');
            $this->post('/payroll/batches', ['batch_id' => $batch->id])->assertSessionHasNoErrors();
        }
        $due = TeacherDue::whereBatchId($first->id)->sole();
        $this->post("/payroll/dues/{$due->id}/payouts", $this->payload(['amount' => '500']))->assertSessionHasNoErrors();
        $first->update(['teacher_id' => $other->id]);
        $this->actingAs($this->perStudent)->get('/payroll')->assertOk()
            ->assertSee('Morning German (A1)')->assertSee('Evening German (A2)')->assertDontSee('Other private batch')
            ->assertViewHas('filters', fn ($filters) => array_column($filters, 'name') === ['batch_id', 'level', 'state'])
            ->assertSee('Partially paid')->assertSee('Unpaid')->assertDontSee('Paid this month');
        $this->get('/payroll?batch_id='.$first->id.'&year=2020&month=1&kind=salary')->assertOk()
            ->assertViewHas('dues', fn ($dues) => $dues->total() === 1 && $dues->first()->is($due))
            ->assertViewHas('kpis', fn ($items) => array_column($items, 'value') === [
                currency_format('1500.00'), currency_format('500.00'), currency_format('1000.00'),
            ]);
        $this->get('/payroll?level=A2&state=due')->assertOk()
            ->assertViewHas('dues', fn ($dues) => $dues->total() === 1 && $dues->first()->batch_id === $second->id);
        $this->get('/payroll?state=partial')->assertOk()->assertViewHas('dues', fn ($dues) => $dues->total() === 1 && $dues->first()->is($due));
        $this->get('/payroll?state=paid')->assertOk()->assertSee('No earnings match these filters.');
        $this->get('/payroll?batch_id='.$foreign->id)->assertOk()->assertDontSee('Other private batch');
    }

    public function test_monthly_teacher_keeps_salary_cards_and_period_filters_even_with_assigned_batches(): void
    {
        $running = $this->batch($this->salaried);
        $this->actingAs($this->salaried)->get('/payroll')->assertOk()
            ->assertViewHas('filters', fn ($filters) => array_column($filters, 'name') === ['year', 'month', 'kind', 'state'])
            ->assertViewHas('kpis', fn ($cards) => array_column($cards, 'label') === ['Dues', 'Outstanding', 'Paid this month'])
            ->assertDontSee('filter_batch_id')->assertDontSee('filter_level')->assertSee('filter_year')->assertSee('filter_month')->assertSee('filter_kind');
        $this->actingAs($this->admin)->post('/payroll/salaries', ['period' => now()->format('Y-m')])->assertSessionHasNoErrors();
        $this->actingAs($this->salaried)->get('/payroll?year=2020&month=2')->assertOk()
            ->assertDontSee('Salary '.now()->format('M Y'))->assertSee('Paid in Feb 2020');
        $this->get('/payroll?batch_id='.$running->id)->assertOk()->assertSee('Salary '.now()->format('M Y'));
    }

    private function payload(array $data = []): array
    {
        return array_merge(['amount' => '20000', 'method' => 'bank', 'reference' => 'TX-1', 'submission_key' => 'payout-key-0000000001'], $data);
    }

    public function test_salary_generation_targets_active_fixed_salary_teachers_once(): void
    {
        User::factory()->create(['role' => 'teacher', 'is_active' => false, 'salary_type' => 'monthly', 'monthly_salary' => 40000]);
        User::factory()->create(['role' => 'teacher', 'is_active' => true, 'salary_type' => 'monthly', 'monthly_salary' => null]);
        $this->actingAs($this->admin);
        $period = now()->format('Y-m');

        $this->post('/payroll/salaries', ['period' => $period])->assertRedirect('/payroll');
        $due = TeacherDue::sole();
        $this->assertSame($this->salaried->id, $due->teacher_id);
        $this->assertSame('50000.00', $due->amount);
        $this->assertSame($period, $due->period);

        $this->post('/payroll/salaries', ['period' => $period])->assertSessionHas('success', 'Salaries: 0 created, 1 already existed. Per-student teachers are paid per completed batch below.');
        $this->assertDatabaseCount('teacher_dues', 1);

        $this->salaried->update(['monthly_salary' => 60000]);
        $this->assertSame('50000.00', $due->fresh()->amount);

        $this->postJson('/payroll/salaries', ['period' => now()->addMonth()->format('Y-m')])->assertUnprocessable();
    }

    public function test_batch_earning_is_paid_once_when_the_whole_batch_is_completed(): void
    {
        $batch = $this->batch($this->perStudent, 'completed');
        foreach (['active', 'completed', 'completed', 'dropped', 'transferred'] as $status) {
            $this->enroll($batch, $status);
        }
        $this->actingAs($this->admin);
        $this->get('/payroll')->assertOk()->assertSee('Completed batch payout')->assertSee('>'.$batch->name.'</option>', false);

        $this->post('/payroll/batches', ['batch_id' => $batch->id])->assertRedirect();
        $due = TeacherDue::sole();
        $this->assertSame([3, '1500.00', '4500.00', $this->perStudent->id, null, 'batch:'.$batch->id],
            [$due->student_count, $due->rate, $due->amount, $due->teacher_id, $due->period, $due->active_key]);
        $this->assertSame('Batch '.$batch->name, $due->label());
        $this->postJson('/payroll/batches', ['batch_id' => $batch->id])->assertUnprocessable()->assertJsonValidationErrors('batch_id');
        $this->get('/payroll')->assertDontSee('>'.$batch->name.'</option>', false);
        $this->course->update(['teacher_per_student_amount' => 9999]);
        $this->assertSame('4500.00', $due->fresh()->amount);

        // Running batches are not paid until completed, however long they run.
        foreach (['ongoing', 'upcoming'] as $status) {
            $running = $this->batch($this->perStudent, $status);
            $this->enroll($running, 'active');
            $this->postJson('/payroll/batches', ['batch_id' => $running->id])->assertUnprocessable()->assertJsonValidationErrors('batch_id');
        }
        $salaryBatch = $this->batch($this->salaried, 'completed');
        $this->enroll($salaryBatch, 'completed');
        $this->postJson('/payroll/batches', ['batch_id' => $salaryBatch->id])->assertUnprocessable();
        $empty = $this->batch($this->perStudent, 'completed');
        $this->enroll($empty, 'dropped');
        $this->postJson('/payroll/batches', ['batch_id' => $empty->id])->assertUnprocessable();
        $this->assertDatabaseCount('teacher_dues', 1);
    }

    public function test_withdrawing_a_student_recalculates_the_unpaid_batch_due(): void
    {
        $batch = $this->batch($this->perStudent, 'completed');
        foreach (['active', 'active', 'completed'] as $status) {
            $this->enroll($batch, $status);
        }
        $this->actingAs($this->admin)->post('/payroll/batches', ['batch_id' => $batch->id]);
        $this->assertSame('4500.00', TeacherDue::sole()->amount);

        $leaving = $batch->enrollments()->where('status', 'active')->first();
        $this->patch("/enrollments/{$leaving->id}/withdraw", ['dropout_reason' => 'Left the course'])
            ->assertSessionHas('success')->assertSessionMissing('warning');
        $current = TeacherDue::open()->sole();
        $this->assertSame([2, '3000.00', 'batch:'.$batch->id], [$current->student_count, $current->amount, $current->active_key]);
        $this->assertSame(1, TeacherDue::whereNotNull('voided_at')->count());

        // Once paid, the due is left alone and the admin is told to reverse the payout first.
        $this->post("/payroll/dues/{$current->id}/payouts", $this->payload(['amount' => '3000']));
        $next = $batch->enrollments()->where('status', 'active')->first();
        $this->patch("/enrollments/{$next->id}/withdraw", ['dropout_reason' => 'Left the course'])->assertSessionHas('warning');
        $this->assertSame('3000.00', TeacherDue::open()->sole()->amount);

        // After reversing, the next change recalculates; with no students left the due is cancelled.
        $this->post('/payroll/payouts/'.TeacherPayout::sole()->id.'/reverse', ['reason' => 'Recalculate pay']);
        $last = $batch->enrollments()->where('status', 'completed')->first();
        $last->update(['status' => 'active']);
        $this->patch("/enrollments/{$last->id}/withdraw", ['dropout_reason' => 'Left the course'])->assertSessionHas('warning');
        $this->assertSame(0, TeacherDue::open()->count());
    }

    public function test_earlier_monthly_batch_dues_block_completion_pay_until_voided(): void
    {
        $batch = $this->batch($this->perStudent, 'completed');
        $this->enroll($batch, 'completed');
        $period = now()->format('Y-m');
        $monthly = TeacherDue::create(['teacher_id' => $this->perStudent->id, 'kind' => 'batch', 'batch_id' => $batch->id, 'period' => $period,
            'student_count' => 1, 'rate' => 1500, 'amount' => 1500, 'active_key' => 'batch:'.$batch->id.':'.$period,
            'created_by' => $this->admin->id, 'created_at' => now()]);
        $this->actingAs($this->admin);

        $this->postJson('/payroll/batches', ['batch_id' => $batch->id])->assertUnprocessable()->assertJsonValidationErrors('batch_id');
        $this->post("/payroll/dues/{$monthly->id}/void", ['reason' => 'Switch to batch pay'])->assertRedirect();
        $this->post('/payroll/batches', ['batch_id' => $batch->id])->assertRedirect();
        $this->assertSame('1500.00', TeacherDue::where('active_key', 'batch:'.$batch->id)->sole()->amount);
    }

    public function test_month_generation_creates_only_fixed_salaries(): void
    {
        $batch = $this->batch($this->perStudent, 'completed');
        $this->enroll($batch, 'completed');
        $this->actingAs($this->admin);
        $month = now()->format('Y-m');

        $this->post('/payroll/salaries', ['period' => $month])->assertRedirect('/payroll')->assertSessionHas('success',
            'Salaries: 1 created, 0 already existed. Per-student teachers are paid per completed batch below.');
        $this->assertSame(1, TeacherDue::where('kind', 'salary')->count());
        $this->assertSame(0, TeacherDue::where('kind', 'batch')->count());
        $this->post('/payroll/salaries', ['period' => $month]);
        $this->assertDatabaseCount('teacher_dues', 1);
    }

    public function test_payouts_are_capped_idempotent_and_reversible(): void
    {
        $this->actingAs($this->admin)->post('/payroll/salaries', ['period' => now()->format('Y-m')]);
        $due = TeacherDue::sole();

        $this->post("/payroll/dues/{$due->id}/payouts", $this->payload())->assertRedirect();
        $this->post("/payroll/dues/{$due->id}/payouts", $this->payload())->assertRedirect();
        $this->assertDatabaseCount('teacher_payouts', 1);
        $this->postJson("/payroll/dues/{$due->id}/payouts", $this->payload(['amount' => '1']))->assertUnprocessable();
        $this->postJson("/payroll/dues/{$due->id}/payouts", $this->payload(['amount' => '30000.01', 'submission_key' => 'payout-key-0000000002']))->assertUnprocessable();

        $this->post("/payroll/dues/{$due->id}/payouts", $this->payload(['amount' => '30000', 'submission_key' => 'payout-key-0000000003']));
        $due->load('payouts.reversal');
        $this->assertSame(['paid', 0], [$due->state(), $due->outstandingMinor()]);

        $payout = TeacherPayout::orderBy('id')->first();
        $this->assertSame($this->salaried->name, $payout->slip_details['teacher_name']);
        $this->post("/payroll/payouts/{$payout->id}/reverse", ['reason' => 'Wrong bank account'])->assertRedirect("/payroll/payouts/{$payout->id}");
        $this->postJson("/payroll/payouts/{$payout->id}/reverse", ['reason' => 'Second attempt'])->assertUnprocessable();
        $due = $due->fresh()->load('payouts.reversal');
        $this->assertSame(['partial', 2000000], [$due->state(), $due->outstandingMinor()]);
        $this->assertSame(1, AuditLog::where('action', 'teacher_payout.reversed')->count());

        $this->expectException(\LogicException::class);
        $payout->fresh()->update(['amount' => '1']);
    }

    public function test_void_requires_no_posted_payouts_and_allows_regeneration(): void
    {
        $this->actingAs($this->admin)->post('/payroll/salaries', ['period' => now()->format('Y-m')]);
        $due = TeacherDue::sole();
        $this->post("/payroll/dues/{$due->id}/payouts", $this->payload(['amount' => '100']));

        $this->postJson("/payroll/dues/{$due->id}/void", ['reason' => 'Wrong salary'])->assertUnprocessable();
        $this->post('/payroll/payouts/'.TeacherPayout::sole()->id.'/reverse', ['reason' => 'Undo payout']);
        $this->post("/payroll/dues/{$due->id}/void", ['reason' => 'Wrong salary'])->assertRedirect();
        $this->assertNotNull($due->fresh()->voided_at);
        $this->postJson("/payroll/dues/{$due->id}/payouts", $this->payload(['submission_key' => 'payout-key-0000000009']))->assertUnprocessable();

        $this->post('/payroll/salaries', ['period' => now()->format('Y-m')]);
        $this->assertSame(2, TeacherDue::count());
        $this->assertSame(1, TeacherDue::open()->count());
    }

    public function test_teacher_sees_only_own_earnings_read_only_and_student_is_blocked(): void
    {
        $this->actingAs($this->admin)->post('/payroll/salaries', ['period' => now()->format('Y-m')]);
        $batch = $this->batch($this->perStudent, 'completed');
        $this->enroll($batch, 'active');
        $this->post('/payroll/batches', ['batch_id' => $batch->id]);
        $salaryDue = TeacherDue::where('kind', 'salary')->sole();
        $batchDue = TeacherDue::where('kind', 'batch')->sole();
        $this->post("/payroll/dues/{$batchDue->id}/payouts", $this->payload(['amount' => '500']));
        $payout = TeacherPayout::sole();

        $this->actingAs($this->perStudent)->get('/payroll')->assertOk()->assertSee('My Earnings')
            ->assertSee($batch->name)->assertDontSee('Salary '.now()->format('M Y'))->assertDontSee('Generate month');
        $this->get("/payroll/dues/{$batchDue->id}")->assertOk()->assertDontSee('Record payout');
        $this->get("/payroll/payouts/{$payout->id}")->assertOk()->assertDontSee('Reverse payout');
        $this->get("/payroll/dues/{$salaryDue->id}")->assertForbidden();
        $this->post("/payroll/dues/{$batchDue->id}/payouts", $this->payload(['submission_key' => 'payout-key-0000000004']))->assertForbidden();
        $this->post('/payroll/salaries', ['period' => now()->format('Y-m')])->assertForbidden();

        $this->actingAs($this->salaried)->get("/payroll/payouts/{$payout->id}")->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'student', 'is_active' => true]))->get('/payroll')->assertForbidden();
    }

    public function test_teacher_and_student_profiles_render_with_batches_pay_and_enrollments(): void
    {
        $batch = $this->batch($this->perStudent, 'completed');
        $this->enroll($batch, 'active');
        $this->actingAs($this->admin)->post('/payroll/batches', ['batch_id' => $batch->id]);

        $this->get('/teachers/'.$this->perStudent->id)->assertOk()
            ->assertSee('Assigned batches')->assertSee($batch->name)->assertSee('1 / 20')
            ->assertSee('Recent pay')->assertSee('Batch '.$batch->name)->assertSee('Per student per batch');
        $this->get('/teachers/'.$this->salaried->id)->assertOk()->assertSee('No batches assigned yet.')->assertSee('No pay generated yet.');

        $student = Enrollment::sole()->student;
        $this->get('/students/'.$student->id)->assertOk()->assertSee('Enrollments')->assertSee($batch->name)->assertSee('Fees and receipts');
        $this->actingAs($this->perStudent)->get('/students/'.$student->id)->assertOk()->assertDontSee('Fees and receipts');
    }

    public function test_admin_pages_render_and_teacher_form_saves_pay_settings(): void
    {
        $this->actingAs($this->admin)->get('/payroll')->assertOk()->assertSee('Payroll');
        $this->post('/payroll/salaries', ['period' => now()->format('Y-m')]);
        $this->get('/payroll/dues/'.TeacherDue::sole()->id)->assertOk()->assertSee('Record payout');
        $this->get('/payroll?state=outstanding')->assertOk()->assertSee($this->salaried->name);
        $this->get('/payroll?state=paid')->assertOk()->assertDontSee('Salary '.now()->format('M Y'));

        $this->get('/teachers/'.$this->perStudent->id.'/edit')->assertOk()->assertSee('Pay type');
        $this->put('/teachers/'.$this->perStudent->id, ['name' => 'Per Student', 'email' => $this->perStudent->email,
            'phone' => '0300', 'address' => 'Street', 'salary_type' => 'monthly', 'monthly_salary' => '45000.50'])->assertRedirect();
        $this->assertSame(['monthly', '45000.50'], [$this->perStudent->fresh()->salary_type, (string) $this->perStudent->fresh()->monthly_salary]);
    }
}
