<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Lead;
use App\Models\User;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private Batch $batch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $course = Course::create(['name' => 'German', 'level' => 'A1', 'total_fee' => '100.01', 'teacher_per_student_amount' => 0, 'duration_weeks' => 12, 'is_active' => true]);
        $teacher = User::factory()->create(['role' => 'teacher', 'is_active' => true]);
        $this->batch = Batch::create(['name' => 'Upcoming A1', 'course_id' => $course->id, 'teacher_id' => $teacher->id,
            'start_date' => today()->addWeek(), 'end_date' => today()->addMonths(3), 'status' => 'upcoming', 'max_students' => 10]);
    }

    private function data(): array
    {
        return ['name' => 'New Learner', 'email' => 'admission@example.com', 'phone' => '03001234567',
            'address' => 'Karachi', 'father_name' => 'Father', 'cnic' => '3520112345678',
            'batch_id' => $this->batch->id, 'discount_amount' => '10.00', 'installments' => 3];
    }

    public function test_admission_offers_full_pay_or_manual_installments_only(): void
    {
        $this->get('/students/create')->assertOk()->assertSee('Full Now')->assertSee('for="fee_mode_installments"', false)
            ->assertSee('type="radio" name="fee_payment_mode"', false)->assertDontSee('<select class="form-select" id="installments"', false)
            ->assertDontSee('monthly installments')->assertDontSee('id="custom_schedule"', false);
        $dates = [today()->addDays(3)->toDateString(), today()->addDays(17)->toDateString()];
        $this->post('/students', array_merge($this->data(), ['fee_payment_mode' => 'installments', 'schedule' => [
            ['amount' => '40.00', 'due_date' => $dates[0]], ['amount' => '50.01', 'due_date' => $dates[1]],
        ]]))->assertSessionHasNoErrors()->assertRedirect('/students');
        $rows = Enrollment::sole()->feeInstallments()->orderBy('due_date')->get();
        $this->assertSame($dates, $rows->map(fn ($row) => $row->due_date->toDateString())->all());
        $this->assertSame(['40.00', '50.01'], $rows->pluck('amount')->all());
    }

    public function test_current_admission_form_requires_payment_selection_after_reset(): void
    {
        $this->post('/students', $this->data() + ['payment_choice_required' => '1'])
            ->assertSessionHasErrors('fee_payment_mode');
        $this->assertDatabaseCount('enrollments', 0);
    }

    public function test_full_pay_creates_one_due_without_marking_it_paid(): void
    {
        $this->post('/students', array_merge($this->data(), ['fee_payment_mode' => 'full']))
            ->assertSessionHasNoErrors()->assertRedirect('/students');
        $row = Enrollment::sole()->feeInstallments()->sole();
        $this->assertSame('90.01', $row->amount);
        $this->assertSame('pending', $row->status);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_manual_installments_require_two_complete_rows_and_exact_total(): void
    {
        foreach ([null, [['amount' => '90.01', 'due_date' => today()->toDateString()]],
            [['amount' => '40', 'due_date' => today()->toDateString()], ['amount' => '50.01']],
            [['amount' => '40', 'due_date' => today()->toDateString()], ['amount' => '40', 'due_date' => today()->addDay()->toDateString()]],
        ] as $schedule) {
            $this->post('/students', array_merge($this->data(), ['fee_payment_mode' => 'installments', 'schedule' => $schedule]))
                ->assertSessionHasErrors();
            $this->assertDatabaseCount('enrollments', 0);
            $this->assertDatabaseMissing('users', ['email' => 'admission@example.com']);
        }
    }

    public function test_registration_and_admission_are_one_transaction_with_exact_fee_plan(): void
    {
        $this->get('/students/create')->assertOk()->assertSee('Upcoming A1')->assertSee('How will the fee be paid?');
        $this->post('/students', $this->data())->assertRedirect('/students')->assertSessionHasNoErrors();
        $student = User::where('email', 'admission@example.com')->sole();
        $enrollment = Enrollment::sole();
        $this->assertSame('student', $student->role);
        $this->assertSame('Father', $student->father_name);
        $this->assertSame($student->id, $enrollment->student_id);
        $this->assertSame('100.01', $enrollment->total_fee);
        $this->assertSame('10.00', $enrollment->discount_amount);
        $this->assertCount(3, $enrollment->feeInstallments);
        $this->assertSame(9001, $enrollment->feeInstallments->sum(fn ($row) => Money::minor($row->amount)));
        $this->post('/students', $this->data())->assertSessionHasErrors('email');
        $this->assertSame(1, Enrollment::count());
    }

    public function test_admission_fee_is_a_separate_charge_kept_across_transfer_and_first_admission_only(): void
    {
        $this->get('/students/create')->assertSee('name="admission_fee"', false);
        $this->post('/students', ['batch_id' => null, 'admission_fee' => '20'] + $this->data())->assertSessionHasErrors('admission_fee');
        $this->post('/students', ['admission_fee' => '20'] + $this->data())->assertSessionHasNoErrors();
        $row = Enrollment::sole();
        $this->assertSame(['30.01', '30.00', '30.00'], $row->feeInstallments()->orderBy('id')->get()->pluck('amount')->all());
        $this->assertSame('90.01', $row->remaining_fee);
        $charge = $row->charges()->sole();
        $this->assertSame(['admission', '20.00'], [$charge->type, $charge->amount]);
        $this->assertSame(2000, $row->fresh()->chargesDueMinor());
        $this->get('/students/create?student_id='.$row->student_id)->assertDontSee('name="admission_fee"', false);
        $target = $this->batch->replicate();
        $target->name = 'Evening';
        $target->save();
        $this->post('/students', ['student_id' => $row->student_id, 'batch_id' => $target->id, 'admission_fee' => '5'])->assertSessionHasErrors('admission_fee');
        $moved = app(\App\Services\EnrollmentService::class)->transferStudent($row->id, $target->id);
        $this->assertSame($row->id, $moved->id);
        $this->assertSame('90.01', $moved->remaining_fee);
        $this->assertSame(1, \App\Models\EnrollmentCharge::count());
        $this->get('/students/'.$row->student_id.'?admission='.$moved->id)->assertOk()->assertSee('Separate charges')->assertSee('Admission fee');
    }

    public function test_charge_payments_have_own_receipts_reversals_and_report_lines(): void
    {
        $this->post('/students', ['admission_fee' => '20'] + $this->data())->assertSessionHasNoErrors();
        $row = Enrollment::sole();
        $charge = $row->charges()->sole();
        $service = app(\App\Services\PaymentService::class);
        $payCharge = fn ($amount, $key) => $service->payCharge($charge->id, $amount, 'cash', str_repeat($key, 20), auth()->user());
        $first = $payCharge('8', 'a');
        $this->assertSame($first->id, $payCharge('8', 'a')->id);
        $this->assertSame($charge->id, $first->enrollment_charge_id);
        $this->assertCount(0, $first->allocations);
        $this->assertSame('90.01', $row->fresh()->remaining_fee);
        $this->assertSame('0.00', $row->fresh()->paid_amount);
        try {
            $payCharge('12.01', 'x');
            $this->fail('Overpayment accepted.');
        } catch (\Illuminate\Validation\ValidationException) {
        }
        $level = $service->pay($row->id, '15', 'cash', str_repeat('b', 20), auth()->user());
        $this->assertSame('90.01', $level->receipt_details['fee_summary']['payable']);
        $this->assertSame(1200, $charge->fresh()->dueMinor());
        $this->get('/payments/'.$first->id)->assertOk()->assertSee('Admission fee Receipt')->assertSee('Outstanding after this payment');
        $this->post('/enrollment-charges/'.$charge->id.'/payments', ['amount' => '12', 'method' => 'bank', 'submission_key' => str_repeat('c', 20)])
            ->assertRedirect();
        $this->assertSame(0, $charge->fresh()->dueMinor());
        $service->reverse($first, auth()->user(), 'Incorrect amount received');
        $this->assertSame(800, $charge->fresh()->dueMinor());
        $this->get('/fees/reports')->assertOk()->assertViewHas('net', '27.00')
            ->assertViewHas('kpis', fn ($items) => collect($items)->firstWhere('label', 'Admission fees')['value'] === currency_format('12.00')
                && collect($items)->firstWhere('label', 'Level fees')['value'] === currency_format('15.00'));
        $csv = $this->get('/fees/reports?export=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('"Admission fee",-8.00', $csv);
        $this->assertStringContainsString('"Level fee",15.00', $csv);
        $service->changeDiscount($row, '100', auth()->user(), 'Full level waiver', ['method' => 'cash', 'submission_key' => str_repeat('z', 20)]);
        $this->assertSame('15.00', $row->fresh()->refunded_amount);
        $this->assertSame('0.00', $row->fresh()->remaining_fee);
        $this->assertSame(800, $charge->fresh()->dueMinor());
    }

    public function test_transfer_charge_is_added_to_destination_and_not_to_corrections_or_withdrawn_transfers(): void
    {
        $this->post('/students', $this->data())->assertSessionHasNoErrors();
        $row = Enrollment::sole();
        $target = $this->batch->replicate();
        $target->name = 'Evening';
        $target->save();
        $service = app(\App\Services\EnrollmentService::class);
        $this->expectExceptionOnce(fn () => $service->transferStudent($row->id, $target->id, null, 'Wrong batch chosen', chargeMinor: 500));
        $this->post('/enrollments/'.$row->id.'/transfer', ['new_batch_id' => $target->id, 'source_batch_id' => $this->batch->id,
            'transfer_date' => today()->toDateString(), 'transfer_reason' => 'Prefers evening', 'transfer_charge' => '5'])->assertSessionHasNoErrors();
        $moved = Enrollment::whereBatchId($target->id)->sole();
        $charge = $moved->charges()->sole();
        $this->assertSame(['transfer', '5.00', 'Prefers evening'], [$charge->type, $charge->amount, $charge->note]);
        $this->assertSame('90.01', $moved->remaining_fee);
        $this->assertSame('5.00', \App\Models\AuditLog::where('action', 'enrollment.transferred')->latest('id')->first()->changes['transfer_charge']);
        $service->dropStudent($moved->id, today(), 'Family travel');
        $third = $this->batch->replicate();
        $third->name = 'Weekend';
        $third->save();
        $this->expectExceptionOnce(fn () => $service->transferStudent($moved->id, $third->id, today()->toDateString(), expectedStatus: 'dropped', chargeMinor: 500));
        $this->assertSame(1, \App\Models\EnrollmentCharge::count());
    }

    private function expectExceptionOnce(callable $call): void
    {
        try {
            $call();
            $this->fail('Transfer charge was accepted.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('No transfer charge', $exception->getMessage());
        }
    }

    public function test_pending_registration_can_charge_once_and_later_level_cannot_repeat_it(): void
    {
        $this->post('/students', ['batch_id' => null] + $this->data())->assertSessionHasNoErrors();
        $student = User::where('email', 'admission@example.com')->sole();
        $this->get('/students/create?student_id='.$student->id)->assertSee('name="admission_fee"', false);
        $this->post('/students', ['student_id' => $student->id, 'batch_id' => $this->batch->id, 'admission_fee' => '20'])->assertSessionHasNoErrors();
        $next = $this->batch->replicate();
        $course = $this->batch->course->replicate();
        $course->level = 'A2';
        $course->save();
        $next->course_id = $course->id;
        $next->name = 'Upcoming A2';
        $next->save();
        $data = ['student_id' => $student->id, 'batch_id' => $next->id];
        $this->post('/students', $data + ['admission_fee' => '20'])->assertSessionHasErrors('admission_fee');
        $this->post('/students', $data)->assertSessionHasNoErrors();
        $this->assertCount(0, Enrollment::whereBatchId($next->id)->sole()->charges);
    }

    public function test_custom_schedule_stays_level_only_with_admission_charge(): void
    {
        $this->post('/students', ['admission_fee' => '10.50', 'schedule' => [
            ['amount' => '60', 'due_date' => today()->addMonth()->toDateString()],
            ['amount' => '30.01', 'due_date' => today()->toDateString()],
        ]] + $this->data())->assertSessionHasNoErrors();
        $this->assertSame(['30.01', '60.00'], Enrollment::sole()->feeInstallments()->orderBy('due_date')->get()->pluck('amount')->all());
        $this->assertSame('10.50', Enrollment::sole()->charges()->sole()->amount);
    }

    public function test_failed_admission_leaves_no_student_or_fee_plan(): void
    {
        $this->batch->update(['max_students' => 0]);
        $this->from('/students/create')->post('/students', $this->data())->assertRedirect('/students/create')
            ->assertSessionHasErrors('batch_id')->assertSessionHasInput('name', 'New Learner');
        $this->assertDatabaseMissing('users', ['email' => 'admission@example.com']);
        $this->assertDatabaseCount('enrollments', 0);
        $this->assertDatabaseCount('fee_installments', 0);
    }

    public function test_open_leads_use_shared_registration_form_and_cannot_convert_twice(): void
    {
        foreach (['qualified', 'submitted'] as $status) {
            $lead = Lead::create(['name' => 'Latest '.$status, 'phone' => '03001234567', 'email' => $status.'@example.com',
                'status' => $status, 'raw_payload' => ['name' => 'Old name']]);
            $this->get(route('leads.convert', $lead))->assertOk()->assertSee('Latest '.$status)
                ->assertSee('How will the fee be paid?')->assertSee('Upcoming A1');
            $this->post(route('leads.convert.store', $lead), array_replace($this->data(), ['email' => $status.'@example.com']))
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame('converted', $lead->fresh()->status);
            $this->assertNotNull($lead->fresh()->student_id);
            $this->post(route('leads.convert.store', $lead), $this->data())->assertStatus(422);
        }
        $this->assertSame(2, Enrollment::count());
    }

    public function test_failed_lead_admission_preserves_open_lead(): void
    {
        $lead = Lead::create(['name' => 'Interested', 'phone' => '03001234567', 'status' => 'qualified']);
        $this->batch->update(['status' => 'cancelled']);
        $this->post(route('leads.convert.store', $lead), $this->data())->assertSessionHasErrors('batch_id');
        $this->assertSame('qualified', $lead->fresh()->status);
        $this->assertNull($lead->fresh()->student_id);
        $this->assertDatabaseMissing('users', ['email' => 'admission@example.com']);
        $lead->update(['status' => 'rejected']);
        $this->get(route('leads.convert', $lead))->assertStatus(422);
    }

    public function test_profile_only_registration_and_permissions_remain_explicit(): void
    {
        $this->post('/students', array_replace($this->data(), ['batch_id' => null]))->assertRedirect('/students')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('enrollments', 0);
        foreach (['teacher', 'student'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role, 'is_active' => true]));
            $this->get('/students/create')->assertForbidden();
            $this->post('/students', $this->data())->assertForbidden();
        }
    }

    public function test_existing_student_uses_same_form_and_exact_fixed_discount_without_duplicate_account(): void
    {
        $student = User::factory()->create(['role' => 'student', 'is_active' => true, 'phone' => '03009998888',
            'father_name' => 'Saved father', 'cnic' => '3520112345678', 'address' => 'Saved address',
            'date_of_birth' => '2000-01-02', 'emergency_contact' => '03001112222']);
        $before = User::count();
        foreach (['/students/create', '/enrollments/create'] as $url) {
            $page = $this->get($url.'?student_id='.$student->id)->assertOk()->assertViewIs('admin.people.form')->assertSee('Student admission')
                ->assertSee('name="discount_amount"', false)->assertDontSee('name="discount_percentage"', false)
                ->assertSee('name="email"', false)->assertSee('value="Saved father"', false)
                ->assertSee('value="Saved address"', false)->assertSee('value="2000-01-02"', false)
                ->assertSee('value="03009998888"', false)->assertSee('readonly', false);
            $this->assertSame(1, substr_count($page->getContent(), 'id="batch_id"'));
            $this->assertSame(1, substr_count($page->getContent(), 'id="discount_amount"'));
        }
        $this->post('/students', ['student_id' => $student->id, 'batch_id' => $this->batch->id, 'discount_amount' => '7.13', 'installments' => 3,
            'name' => 'Tampered', 'email' => 'tampered@example.com', 'phone' => 'letters', 'address' => 'Changed',
            'father_name' => 'Changed', 'date_of_birth' => 'invalid', 'cnic' => 'invalid', 'is_active' => 0])
            ->assertRedirect('/students')->assertSessionHasNoErrors();
        $this->assertSame($before, User::count());
        $this->assertSame('Saved father', $student->fresh()->father_name);
        $this->assertSame('Saved address', $student->fresh()->address);
        $this->assertSame('03009998888', $student->fresh()->phone);
        $this->assertTrue($student->fresh()->is_active);
        $this->assertSame('7.13', Enrollment::sole()->discount_amount);
        $this->assertSame(9288, Enrollment::sole()->feeInstallments->sum(fn ($row) => Money::minor($row->amount)));
    }

    public function test_excess_fixed_discount_rolls_back_registration(): void
    {
        $this->post('/students', array_replace($this->data(), ['discount_amount' => '100.02']))->assertSessionHasErrors('discount_amount');
        $this->assertDatabaseMissing('users', ['email' => 'admission@example.com']);
        $this->assertDatabaseCount('enrollments', 0);
    }

    public function test_shared_form_accepts_custom_schedule_with_fixed_discount(): void
    {
        $this->post('/students', array_replace($this->data(), ['discount_amount' => '7.13', 'schedule' => [
            ['amount' => '40.00', 'due_date' => today()->toDateString()],
            ['amount' => '52.88', 'due_date' => today()->addMonth()->toDateString()],
            ['amount' => '', 'due_date' => ''],
        ]]))->assertRedirect('/students')->assertSessionHasNoErrors();
        $this->assertSame(['40.00', '52.88'], Enrollment::sole()->feeInstallments->pluck('amount')->all());
        $this->assertSame('7.13', Enrollment::sole()->discount_amount);
    }

    public function test_students_table_contains_admission_columns_and_package_action_without_second_tab(): void
    {
        $this->post('/students', $this->data())->assertSessionHasNoErrors();
        $this->get('/students')->assertOk()->assertDontSee('Multi-level package')->assertDontSee('Enrollment status')->assertDontSee('>Admitted<', false)
            ->assertSee('Discount')->assertSee('Outstanding')->assertSee('Upcoming A1')->assertSee('A1')
            ->assertSee(route('students.show', ['student' => Enrollment::sole()->student_id, 'admission' => Enrollment::sole()->id]).'#admission-details', false)
            ->assertSee('View / transfer / withdraw')->assertDontSee(route('enrollments.show', Enrollment::sole()), false)
            ->assertDontSee('Students &amp; Admissions', false)->assertDontSee('aria-label="Students and admissions"', false);
    }

    public function test_edit_admission_preserves_total_and_rejects_stale_or_mismatched_submissions(): void
    {
        $this->post('/students', $this->data())->assertSessionHasNoErrors();
        $row = Enrollment::sole();
        $other = User::factory()->create(['role' => 'student']);
        $target = route('enrollments.update-admission', [$row->student_id, $row]);
        $profile = route('students.show', ['student' => $row->student_id, 'admission' => $row->id]);
        $this->get('/students')->assertOk()->assertSee('Edit Student')->assertDontSee('Edit Admission');
        $this->get($profile)->assertOk()->assertSee('Edit Admission');
        $html = $this->get($profile.'&edit_admission=1')->assertOk()->assertSee('Save date and installments')
            ->assertSee('Edit discount')->assertSee($target, false)->getContent();
        $this->assertSame(1, preg_match('/name="edit_key" value="([a-f0-9]{64})"/', $html, $key));
        $items = $row->feeInstallments()->orderBy('id')->get();
        $data = ['edit_key' => $key[1], 'admission_date' => today()->subDay()->toDateString(),
            'edit_reason' => 'Correct original registration date', 'schedule' => []];
        foreach ($items as $i => $item) {
            $data['schedule'][$item->id] = ['amount' => ['20.00', '30.00', '40.02'][$i], 'due_date' => today()->addWeeks($i + 1)->toDateString()];
        }
        $this->patch(route('enrollments.update-admission', [$other, $row]), $data)->assertNotFound();
        $this->patch($target, $data)->assertSessionHasErrors('schedule');
        $this->assertTrue($row->fresh()->enrollment_date->isToday());
        $data['schedule'][$items->last()->id]['amount'] = '40.01';
        $this->patch($target, $data)->assertSessionHasNoErrors()->assertRedirect($profile);
        $this->assertTrue($row->fresh()->enrollment_date->isYesterday());
        $this->assertSame('40.01', $items->last()->fresh()->amount);
        $this->assertTrue($items->first()->fresh()->due_date->isSameDay(today()->addWeek()));
        $this->assertSame('90.01', $row->fresh()->remaining_fee);
        $this->patch($target, $data)->assertSessionHasErrors('admission');
        $this->assertDatabaseHas('audit_logs', ['action' => 'enrollment.edited', 'reason' => $data['edit_reason']]);
        $this->actingAs($row->student)->patch($target, $data)->assertForbidden();
    }

    public function test_payment_locks_date_and_allocated_installment_but_allows_unpaid_due_date_change(): void
    {
        $this->post('/students', $this->data())->assertSessionHasNoErrors();
        $row = Enrollment::sole();
        $ledger = app(\App\Services\PaymentService::class);
        $receipt = $ledger->pay($row->id, '5.00', 'cash', (string) \Illuminate\Support\Str::uuid(), auth()->user());
        $state = app(\App\Services\AdmissionEditService::class)->state($row);
        $target = route('enrollments.update-admission', [$row->student_id, $row]);
        $data = ['edit_key' => $state['key'], 'edit_reason' => 'Move the next due date',
            'admission_date' => today()->subDay()->toDateString()];
        foreach ($state['schedule'] as $id => $item) {
            $data['schedule'][$id] = ['due_date' => today()->addMonths(3)->toDateString(), 'amount' => $item['amount']];
        }
        $this->patch($target, $data)->assertSessionHasErrors('admission_date');
        $data['admission_date'] = $state['date'];
        $this->patch($target, $data)->assertSessionHasErrors('schedule');
        unset($data['schedule'][$receipt->allocations()->sole()->fee_installment_id]);
        $this->patch($target, $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($receipt->receipt_details, $receipt->fresh()->receipt_details);
        $ledger->assertReconciled($row->fresh());
    }

    public function test_staff_need_admissions_access_for_details_and_edit_access_for_actions(): void
    {
        $this->post('/students', $this->data())->assertSessionHasNoErrors();
        $row = Enrollment::sole();
        $profile = '/students/'.$row->student_id;
        $url = $profile.'?admission='.$row->id;
        $staff = User::factory()->create(['role' => 'staff', 'is_active' => true]);
        $grant = fn ($module) => \App\Models\RolePermission::create(['role' => 'staff', 'module' => $module, 'action' => 'view', 'allowed' => true]);
        $grant('students');
        $this->actingAs($staff)->get($profile)->assertOk()->assertDontSee('Fee agreement');
        $this->get($url)->assertForbidden();
        $grant('enrollments');
        $this->get($url)->assertOk()->assertSee('Fee agreement')->assertDontSee('Edit discount')->assertDontSee('Withdraw enrollment')->assertDontSee('Edit Admission');
        $this->patch(route('enrollments.update-admission', [$row->student_id, $row]))->assertForbidden();
    }

    public function test_missing_profile_fields_are_editable_validated_and_saved_with_admission(): void
    {
        $student = User::factory()->create(['role' => 'student', 'is_active' => true, 'phone' => null,
            'address' => null, 'father_name' => null, 'cnic' => null, 'date_of_birth' => null, 'emergency_contact' => null]);
        $originalName = $student->name;
        $html = $this->get('/students/create?student_id='.$student->id)->assertOk()->getContent();
        foreach (['phone', 'address', 'father_name', 'cnic', 'date_of_birth', 'emergency_contact'] as $field) {
            preg_match('/<input[^>]*id="'.$field.'"[^>]*>/', $html, $match);
            $this->assertNotEmpty($match);
            $this->assertStringNotContainsString('readonly', $match[0]);
        }
        $data = ['student_id' => $student->id, 'batch_id' => $this->batch->id, 'name' => 'Overwrite attempt',
            'phone' => '03009998888', 'address' => 'Added address', 'father_name' => 'Added father',
            'cnic' => '3520112345678', 'date_of_birth' => '2001-02-03', 'emergency_contact' => '03001112222'];
        $this->post('/students', array_replace($data, ['phone' => 'invalid']))->assertSessionHasErrors('phone');
        $this->assertNull($student->fresh()->father_name);
        $this->post('/students', $data)->assertRedirect('/students')->assertSessionHasNoErrors();
        $this->assertSame($originalName, $student->fresh()->name);
        $this->assertSame('Added father', $student->fresh()->father_name);
        $this->assertSame('Added address', $student->fresh()->address);
        $this->assertSame('03009998888', $student->fresh()->phone);
        $this->assertSame('2001-02-03', $student->fresh()->date_of_birth->format('Y-m-d'));
    }

    public function test_profile_completion_rolls_back_with_failed_admission_and_cannot_overwrite_concurrent_fill(): void
    {
        $student = User::factory()->create(['role' => 'student', 'is_active' => true, 'father_name' => null]);
        $this->batch->update(['max_students' => 0]);
        $data = ['student_id' => $student->id, 'batch_id' => $this->batch->id, 'father_name' => 'Unsaved father'];
        $this->post('/students', $data)->assertSessionHasErrors('batch_id');
        $this->assertNull($student->fresh()->father_name);
        $this->batch->update(['max_students' => 10]);
        $student->update(['father_name' => 'Filled by another request']);
        app(\App\Services\StudentRegistrationService::class)->register($data);
        $this->assertSame('Filled by another request', $student->fresh()->father_name);
    }
}
