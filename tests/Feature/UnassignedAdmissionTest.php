<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentService;
use App\Support\EnrollmentLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UnassignedAdmissionTest extends TestCase
{
    use RefreshDatabase;

    private Course $course;

    private Batch $batch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $this->course = Course::create(['name' => 'German', 'level' => 'A1', 'total_fee' => '100', 'duration_weeks' => 8,
            'teacher_per_student_amount' => 0, 'is_active' => true]);
        $this->batch = Batch::create(['name' => 'Later A1', 'course_id' => $this->course->id,
            'teacher_id' => User::factory()->create(['role' => 'teacher', 'is_active' => true])->id,
            'start_date' => today()->addWeek(), 'end_date' => today()->addMonths(2), 'status' => 'upcoming', 'max_students' => 10]);
    }

    private function data(array $extra = []): array
    {
        return $extra + ['name' => 'Waiting Student', 'email' => 'waiting@example.com', 'phone' => '03001234567', 'address' => 'Karachi',
            'course_id' => $this->course->id, 'admission_fee' => '10', 'fee_payment_mode' => 'installments', 'payment_choice_required' => '1',
            'schedule' => [['amount' => '40', 'due_date' => today()->toDateString()], ['amount' => '60', 'due_date' => today()->addDays(18)->toDateString()]],
            'received_fee' => '20', 'received_admission_fee' => '10', 'received_method' => 'cash', 'received_key' => 'unassigned-single-key01'];
    }

    public function test_single_level_collects_partial_payment_and_assigns_without_replacing_financial_history(): void
    {
        $this->post('/students', $this->data())->assertSessionHasNoErrors()->assertRedirect();
        $row = Enrollment::sole();
        $this->assertNull($row->batch_id);
        $this->assertSame('80.00', $row->remaining_fee);
        $this->assertSame(0, $row->charges()->sole()->dueMinor());
        $snapshot = Payment::orderBy('id')->get()->map->getAttributes()->all();
        $scheduleIds = $row->feeInstallments->modelKeys();
        $this->get(EnrollmentLink::detail($row))->assertOk()->assertSee('Assign first batch');
        $this->get(route('enrollments.show', $row))->assertOk();
        $this->get(route('fees.student', $row->student_id))->assertOk();
        $this->get('/admin/dashboard')->assertOk();
        $this->get('/students')->assertOk()->assertSee('Waiting Student');
        $this->get('/enrollments?course_id='.$this->course->id)->assertOk()->assertSee('Waiting Student');
        $this->get('/reports?type=enrollments&course_id='.$this->course->id)->assertOk();
        $this->course->update(['total_fee' => '150.00']);
        $this->post(route('enrollments.assign-batch', $row), ['batch_id' => $this->batch->id])->assertSessionHasNoErrors();
        $this->assertSame($this->batch->id, $row->fresh()->batch_id);
        $this->assertSame('100.00', $row->fresh()->total_fee);
        $this->assertSame($snapshot, Payment::orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame($scheduleIds, $row->fresh()->feeInstallments->modelKeys());
        $this->assertDatabaseCount('enrollments', 1);
        $this->assertDatabaseCount('enrollment_charges', 1);
    }

    public function test_single_full_payment_and_receipt_work_without_batch_and_reversal_keeps_original(): void
    {
        $this->post('/students', $this->data(['fee_payment_mode' => 'full', 'received_fee' => '100', 'schedule' => null]))->assertSessionHasNoErrors();
        $row = Enrollment::sole();
        $this->assertSame('0.00', $row->remaining_fee);
        $payment = Payment::whereNull('enrollment_charge_id')->sole();
        $receipt = $payment->receipt_details;
        $this->get(route('payments.show', $payment))->assertOk()->assertSee('Awaiting batch');
        app(PaymentService::class)->reverse($payment, auth()->user(), 'Mistaken collection');
        $this->assertSame($receipt, $payment->fresh()->receipt_details);
        $this->assertSame('100.00', $row->fresh()->remaining_fee);
    }

    public function test_failed_collection_rolls_back_student_schedule_and_charges(): void
    {
        $this->post('/students', $this->data(['received_admission_fee' => '11']))->assertSessionHasErrors();
        $this->assertDatabaseMissing('users', ['email' => 'waiting@example.com']);
        $this->assertDatabaseCount('enrollments', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('enrollment_charges', 0);
    }

    public function test_reused_collection_key_cannot_create_another_financial_admission(): void
    {
        $this->post('/students', $this->data())->assertSessionHasNoErrors();
        $this->post('/students', $this->data(['email' => 'another@example.com']))->assertSessionHasErrors('submission_key');
        $this->assertDatabaseCount('enrollments', 1);
        $this->assertDatabaseCount('payments', 2);
        $this->assertDatabaseMissing('users', ['email' => 'another@example.com']);
    }

    public function test_staff_without_fee_permission_cannot_collect_through_admission(): void
    {
        $this->put('/accounts/permissions', ['permissions' => ['staff' => ['students' => ['view' => '1', 'create' => '1']]]])->assertRedirect();
        $staff = User::factory()->create(['role' => 'staff', 'is_active' => true]);
        $this->actingAs($staff)->post('/students', $this->data())->assertForbidden();
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('enrollments', 0);
        $this->assertDatabaseMissing('users', ['email' => 'waiting@example.com']);
    }

    public function test_assignment_checks_capacity_status_and_roles_and_replay_is_rejected(): void
    {
        $this->post('/students', $this->data())->assertSessionHasNoErrors();
        $row = Enrollment::sole();
        $url = route('enrollments.assign-batch', $row);
        $this->batch->update(['max_students' => 0]);
        $this->post($url, ['batch_id' => $this->batch->id])->assertSessionHasErrors('batch_id');
        $this->batch->update(['max_students' => 10, 'status' => 'cancelled']);
        $this->post($url, ['batch_id' => $this->batch->id])->assertSessionHasErrors('batch_id');
        $this->assertNull($row->fresh()->batch_id);
        foreach (['teacher', 'student', 'staff'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role, 'is_active' => true]));
            $this->post($url, ['batch_id' => $this->batch->id])->assertForbidden();
        }
    }
}
