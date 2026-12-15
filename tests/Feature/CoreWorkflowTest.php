<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\ClassSession;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\FeeInstallment;
use App\Models\User;
use App\Services\EnrollmentService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class CoreWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $teacher;

    private User $student;

    private Batch $batch;

    private Batch $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->teacher = User::factory()->create(['role' => 'teacher', 'is_active' => true]);
        $this->student = User::factory()->create(['role' => 'student', 'is_active' => true]);
        $course = Course::create(['name' => 'A1', 'level' => 'A1', 'total_fee' => 100,
            'teacher_per_student_amount' => 0, 'duration_weeks' => 12]);
        $data = ['course_id' => $course->id, 'teacher_id' => $this->teacher->id, 'start_date' => today(), 'max_students' => 10, 'status' => 'ongoing'];
        $this->batch = Batch::create($data + ['name' => 'Morning']);
        $this->target = Batch::create($data + ['name' => 'Evening']);
        $this->actingAs($this->admin);
    }

    private function transferData(): array
    {
        return ['new_batch_id' => $this->target->id, 'source_batch_id' => $this->batch->id,
            'transfer_date' => today()->toDateString(), 'transfer_reason' => 'New job requires evening classes'];
    }

    public function test_paid_transfer_preserves_receipts_schedule_and_attendance_across_teachers(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher', 'is_active' => true]);
        $this->target->update(['teacher_id' => $teacher->id]);
        $this->target->schedules()->create(['weekday' => 'mon', 'start_time' => '18:00:00', 'end_time' => '19:00:00']);
        $row = app(EnrollmentService::class)->enrollStudent($this->student->id, $this->batch->id, 10, 3);
        $row->update(['enrollment_date' => today()->subDays(3)]);
        $ledger = app(PaymentService::class);
        $receipt = $ledger->pay($row->id, '40.00', 'cash', (string) Str::uuid(), $this->admin);
        $plan = $row->feeInstallments()->orderBy('id')->get()->toArray();
        $profile = '/students/'.$this->student->id.'?admission='.$row->id;
        $this->get($profile)->assertOk()->assertSee('Transfer batch')->assertSee($teacher->name)->assertSee('Mon 6:00 PM')->assertDontSee('Correct batch');
        $session = fn ($batch, $date) => ClassSession::create(['batch_id' => $batch->id, 'session_date' => $date,
            'start_time' => '09:00', 'end_time' => '10:00', 'topic' => 'Lesson', 'status' => 'scheduled']);
        $past = $session($this->batch, today()->subDay());
        $morning = $session($this->batch, today());
        $evening = $session($this->target, today());
        $past->attendances()->create(['student_id' => $this->student->id, 'status' => 'present']);
        $url = '/enrollments/'.$row->id.'/transfer';
        $this->postJson($url, ['transfer_date' => today()->subDay()->toDateString()] + $this->transferData())->assertUnprocessable();
        $this->post($url, $this->transferData())->assertSessionHasNoErrors()->assertRedirect($profile);
        $row->refresh();
        $this->assertSame($this->target->id, $row->batch_id);
        $this->assertSame('50.00', $row->remaining_fee);
        $this->assertSame($plan, $row->feeInstallments()->orderBy('id')->get()->toArray());
        $this->assertSame('Morning', $receipt->fresh()->receipt_details['batch_name']);
        $this->assertTrue($past->eligibleEnrollments()->exists());
        $this->assertFalse($morning->eligibleEnrollments()->exists());
        $this->assertTrue($evening->eligibleEnrollments()->exists());
        $this->assertDatabaseHas('audit_logs', ['action' => 'enrollment.transferred', 'reason' => 'New job requires evening classes']);
        $this->postJson($url, $this->transferData())->assertUnprocessable();
        $this->assertDatabaseCount('enrollments', 2);
        $this->assertSame(0, app(\App\Services\PayrollService::class)->studentsInBatch($this->batch));
        $this->assertSame(1, app(\App\Services\PayrollService::class)->studentsInBatch($this->target));
        $ledger->assertReconciled($row);
        $ledger->reverse($receipt, $this->admin, 'Check original receipt reversal');
        $this->assertSame('90.00', $row->fresh()->remaining_fee);
        $next = $ledger->pay($row->id, '90.00', 'cash', (string) Str::uuid(), $this->admin);
        $this->assertSame('Evening', $next->receipt_details['batch_name']);
    }

    public function test_fully_paid_transfer_rechecks_capacity_and_level_and_retains_one_paid_plan(): void
    {
        $service = app(EnrollmentService::class);
        $row = $service->enrollStudent($this->student->id, $this->batch->id);
        $ledger = app(PaymentService::class);
        $ledger->pay($row->id, '100.00', 'cash', (string) Str::uuid(), $this->admin);
        $url = '/enrollments/'.$row->id.'/transfer';
        $other = $this->batch->course->replicate();
        $other->level = 'A2';
        $other->save();
        $this->target->update(['course_id' => $other->id]);
        $this->postJson($url, $this->transferData())->assertUnprocessable();
        $this->target->update(['course_id' => $this->batch->course_id, 'max_students' => 1]);
        $service->enrollStudent(User::factory()->create(['role' => 'student', 'is_active' => true])->id, $this->target->id);
        $this->postJson($url, $this->transferData())->assertUnprocessable();
        $this->assertSame($this->batch->id, $row->fresh()->batch_id);
        $this->target->update(['max_students' => 2]);
        $this->postJson($url, $this->transferData())->assertOk();
        $row->refresh();
        $this->assertSame('0.00', $row->remaining_fee);
        $this->assertSame('100.00', $row->paid_amount);
        $ledger->assertReconciled($row);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_unpaid_transfer_moves_one_schedule_without_duplicate_debt(): void
    {
        $source = app(EnrollmentService::class)->enrollStudent($this->student->id, $this->batch->id, 10, 3);
        $response = $this->post('/enrollments/'.$source->id.'/transfer', $this->transferData())->assertRedirect();
        $new = Enrollment::where('transferred_from_enrollment_id', $source->id)->sole();
        $profile = '/students/'.$this->student->id;
        $response->assertRedirect($profile.'?admission='.$new->id);
        $this->get($profile)->assertOk()->assertSee('Admission #'.$new->id)->assertSee(route('enrollments.withdraw', $new), false);
        $this->get($profile.'?admission='.$source->id)->assertOk()->assertSee('Schedule moved')->assertDontSee('Withdraw enrollment');
        $other = User::factory()->create(['role' => 'student']);
        $this->get('/students/'.$other->id.'?admission='.$new->id)->assertNotFound();
        $this->actingAs($this->student)->get($profile.'?admission='.$new->id)->assertForbidden();
        $this->actingAs($this->admin);
        $this->assertSame('transferred', $source->fresh()->status);
        $this->assertSame('0.00', $source->fresh()->remaining_fee);
        $this->assertSame('90.00', $new->remaining_fee);
        $this->assertDatabaseCount('fee_installments', 3);
        $this->assertSame(0, $source->feeInstallments()->count());
        $this->assertSame('90.00', number_format(FeeInstallment::sum('amount'), 2, '.', ''));
        app(PaymentService::class)->pay($new->id, '90.00', 'cash', (string) Str::uuid(), $this->admin);
        $this->assertSame('0.00', $new->fresh()->remaining_fee);
    }

    public function test_withdrawal_preserves_debt_and_receipts_and_blocks_stale_transfer(): void
    {
        $source = app(EnrollmentService::class)->enrollStudent($this->student->id, $this->batch->id);
        $payment = app(PaymentService::class)->pay($source->id, '20.00', 'cash', (string) Str::uuid(), $this->admin);
        $this->postJson('/enrollments/'.$source->id.'/transfer', ['new_batch_id' => $this->target->id])->assertUnprocessable();
        $this->patchJson('/enrollments/'.$source->id.'/withdraw', ['dropout_reason' => 'Student withdrew from course', 'refund_amount' => 5])->assertUnprocessable();
        $this->assertSame('active', $source->fresh()->status);
        $this->patch('/enrollments/'.$source->id.'/withdraw', ['dropout_reason' => 'Student withdrew from course'])->assertRedirect();
        $this->assertSame('dropped', $source->fresh()->status);
        $this->postJson('/enrollments/'.$source->id.'/transfer', $this->transferData())->assertUnprocessable();
        $this->assertSame('80.00', $source->fresh()->remaining_fee);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'amount' => 20]);
        $this->assertDatabaseCount('enrollments', 1);
        $this->assertSame('100.00', $source->feeInstallments()->first()->amount);
    }

    public function test_withdrawn_student_can_transfer_without_reopening_the_attendance_gap(): void
    {
        $row = app(EnrollmentService::class)->enrollStudent($this->student->id, $this->batch->id);
        $row->update(['enrollment_date' => today()->subDays(5)]);
        $ledger = app(PaymentService::class);
        $ledger->pay($row->id, '20.00', 'cash', (string) Str::uuid(), $this->admin);
        app(EnrollmentService::class)->dropStudent($row->id, today()->subDays(2), 'Work schedule changed');
        $profile = '/students/'.$this->student->id.'?admission='.$row->id;
        $this->target->update(['status' => 'completed']);
        $this->get($profile)->assertOk()->assertSee('Transfer batch')->assertSee('No eligible batch available. Please create a batch at the same level.')
            ->assertDontSee(route('batches.create', ['course_id' => $this->batch->course_id]), false)->assertDontSee('Withdraw enrollment');
        $this->target->update(['status' => 'ongoing']);
        $this->get($profile)->assertOk()->assertSee('name="source_status" value="dropped"', false)->assertSee('Evening');
        $url = '/enrollments/'.$row->id.'/transfer';
        $payload = ['source_status' => 'dropped'] + $this->transferData();
        $this->postJson($url, ['transfer_date' => today()->subDays(3)->toDateString()] + $payload)->assertUnprocessable();
        $this->post($url, $payload)->assertSessionHasNoErrors()->assertRedirect($profile);
        $row->refresh();
        $this->assertSame('active', $row->status);
        $this->assertNull($row->dropout_date);
        $this->assertSame($this->target->id, $row->batch_id);
        $this->assertSame('80.00', $row->remaining_fee);
        $ledger->assertReconciled($row);
        $history = Enrollment::findOrFail($row->transferred_from_enrollment_id);
        $this->assertSame('Work schedule changed', $history->dropout_reason);
        $gap = new ClassSession(['batch_id' => $this->batch->id, 'session_date' => today()->subDay()]);
        $this->assertFalse($gap->eligibleEnrollments()->exists());
        $gap->session_date = today()->subDays(2);
        $this->assertTrue($gap->eligibleEnrollments()->exists());
    }

    public function test_receipt_identity_is_a_snapshot_and_dashboards_reconcile_to_ledger(): void
    {
        $enrollment = app(EnrollmentService::class)->enrollStudent($this->student->id, $this->batch->id);
        $payment = app(PaymentService::class)->pay($enrollment->id, '20.00', 'bank', (string) Str::uuid(), $this->admin);
        $originalName = $this->student->name;
        $this->student->update(['name' => 'Changed after payment']);
        $this->get('/payments/'.$payment->id)->assertOk()->assertSee($originalName)->assertDontSee('Changed after payment');
        $this->get('/admin/dashboard')->assertOk()->assertSee(route('students.create'), false)
            ->assertDontSee(route('enrollments.create'), false)->assertViewHas('finance', fn ($rows) => $rows['Outstanding'] === '80.00' && $rows['Net collected'] === '20.00');
        $this->get('/fees/reports')->assertOk()->assertViewHas('net', '20.00');
        $this->actingAs($this->teacher)->get('/teacher/dashboard')->assertOk()->assertSee('Morning')->assertDontSee('Net collected');
        $this->actingAs($this->student)->get('/student/dashboard')->assertOk()->assertSee('Morning')->assertDontSee('Net collected');
    }

    public function test_core_report_routes_render_and_dormant_api_is_not_enabled(): void
    {
        app(EnrollmentService::class)->enrollStudent($this->student->id, $this->batch->id);
        foreach (['enrollments', 'collections', 'dues', 'attendance'] as $type) {
            $this->followingRedirects()->get('/reports/'.$type)->assertOk();
        }
        $this->get('/api/dashboard/admin')->assertNotFound();
        $this->get('/reports/teacher')->assertNotFound();
        foreach (Route::getRoutes() as $route) {
            $action = $route->getActionName();
            if (str_starts_with($action, 'App\\Http\\Controllers\\')) {
                [$class, $method] = explode('@', $action);
                $this->assertTrue(method_exists($class, $method), $action);
            }
        }
    }

    public function test_deferred_commands_do_not_mark_absences_or_deliver_messages(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $this->artisan('attendance:auto-absent')->assertExitCode(1);
        \Illuminate\Support\Facades\Http::fake();
        // Off by default and without credentials: nothing is sent.
        $this->artisan('fees:whatsapp-reminders')->assertExitCode(1);
        \Illuminate\Support\Facades\Http::assertNothingSent();
        \Illuminate\Support\Facades\Notification::assertNothingSent();
        $this->assertDatabaseCount('attendances', 0);
    }
}
