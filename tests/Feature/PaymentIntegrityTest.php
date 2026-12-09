<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Payment;
use App\Models\User;
use App\Services\EnrollmentService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PaymentIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $student;

    private Enrollment $enrollment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->student = User::factory()->create(['role' => 'student', 'is_active' => true]);
        $teacher = User::factory()->create(['role' => 'teacher', 'is_active' => true]);
        $course = Course::create(['name' => 'A1', 'level' => 'A1', 'total_fee' => '100.01',
            'teacher_per_student_amount' => 0, 'duration_weeks' => 12]);
        $batch = Batch::create(['course_id' => $course->id, 'teacher_id' => $teacher->id, 'name' => 'Morning',
            'start_date' => today(), 'status' => 'ongoing', 'max_students' => 10]);
        $this->enrollment = app(EnrollmentService::class)->enrollStudent($this->student->id, $batch->id, 0, 3);
        $this->actingAs($this->admin);
    }

    private function payment(string $amount, ?string $key = null): Payment
    {
        return app(PaymentService::class)->pay($this->enrollment->id, $amount, 'cash', $key ?? (string) Str::uuid(), $this->admin);
    }

    public function test_partial_and_early_payment_preserve_schedule_and_allocate_exactly(): void
    {
        $original = $this->enrollment->feeInstallments()->orderBy('id')->pluck('amount')->all();
        $first = $this->payment('10.00');
        $this->assertSame('10.00', $first->allocations->first()->amount);
        $second = $this->payment('50.00');
        $this->assertSame(2, $second->allocations()->count());
        $this->assertSame('60.00', $this->enrollment->fresh()->paid_amount);
        $this->assertSame($original, $this->enrollment->feeInstallments()->orderBy('id')->pluck('amount')->all());
        $this->payment('40.01');
        $this->assertSame('100.01', $this->enrollment->fresh()->paid_amount);
        $this->assertSame(3, $this->enrollment->feeInstallments()->where('status', 'paid')->count());
        $this->assertSame(3, AuditLog::where('action', 'payment.posted')->count());
    }

    public function test_duplicate_submission_returns_same_receipt_without_changing_totals(): void
    {
        $key = (string) Str::uuid();
        $first = $this->payment('20.00', $key);
        $second = $this->payment('20.00', $key);
        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame('20.00', $this->enrollment->fresh()->paid_amount);
        try {
            $this->payment('21.00', $key);
            $this->fail('Conflicting replay must fail.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('submission_key', $exception->errors());
        }
    }

    public function test_receipt_snapshots_all_remaining_dues_even_for_a_targeted_installment(): void
    {
        $rows = $this->enrollment->feeInstallments()->orderBy('id')->get();
        foreach ($rows as $index => $row) {
            $row->update(['due_date' => today()->addDays(($index - 1) * 10)]);
        }
        $key = (string) Str::uuid();
        $service = app(PaymentService::class);
        $payment = $service->pay($this->enrollment->id, '10.00', 'cash', $key, $this->admin, null, $rows[1]->id);
        $snapshot = $payment->receipt_details['remaining_dues'];
        $this->assertSame('90.01', $snapshot['balance']);
        $this->assertCount(3, $snapshot['installments']);
        $this->assertSame(['Overdue', 'Due today', 'Upcoming'], array_column($snapshot['installments'], 'status'));
        $this->assertSame(\App\Support\Money::decimal(\App\Support\Money::minor($rows[1]->amount) - 1000), $snapshot['installments'][1]['amount']);
        $this->get('/payments/'.$payment->id)->assertOk()->assertSee('Next payment')->assertSee('90.01')->assertSee('Next unpaid installment:')
            ->assertDontSee('<table', false);
        $this->payment('90.01');
        $this->assertSame($snapshot, $payment->fresh()->receipt_details['remaining_dues']);
        $replay = $service->pay($this->enrollment->id, '10.00', 'cash', $key, $this->admin, null, $rows[1]->id);
        $this->assertSame($snapshot, $replay->receipt_details['remaining_dues']);
        $latest = Payment::orderByDesc('id')->first();
        $this->assertSame(['balance' => '0.00', 'installments' => []], $latest->receipt_details['remaining_dues']);
        $this->get('/payments/'.$latest->id)->assertOk()->assertSee('No remaining installments');
        $service->reverse($payment, $this->admin, 'Wrong payment reference');
        $this->assertSame($snapshot, $payment->fresh()->receipt_details['remaining_dues']);
    }

    public function test_historical_receipt_does_not_present_current_dues_as_a_saved_balance(): void
    {
        $payment = $this->payment('10.00');
        $details = $payment->receipt_details;
        unset($details['remaining_dues']);
        unset($details['fee_summary']);
        // Simulate a pre-feature receipt without mutating it through the application.
        \Illuminate\Support\Facades\DB::table('payments')->where('id', $payment->id)->update(['receipt_details' => json_encode($details)]);
        $this->get('/payments/'.$payment->id)->assertOk()->assertSee('A balance snapshot was not saved')
            ->assertSee('Current fee summary')->assertSee('Outstanding now')->assertDontSee('Discount given')->assertDontSee('Fee after discount')
            ->assertDontSee('Outstanding after this payment');
    }

    public function test_fee_summary_shows_discount_and_stays_fixed_after_later_changes(): void
    {
        $service = app(PaymentService::class);
        $service->changeDiscount($this->enrollment, '0', $this->admin, 'Agreed student discount', null, 2000);
        $payment = $this->payment('10.00');
        $expected = ['total_fee' => '100.01', 'discount' => '20.00', 'payable' => '80.01', 'paid' => '10.00', 'outstanding' => '70.01'];
        $this->assertSame($expected, $payment->receipt_details['fee_summary']);
        $this->get('/payments/'.$payment->id)->assertOk()->assertSee('Your fee summary')->assertSee('Total course fee')
            ->assertSee('Discount given')->assertSee('Fee after discount')->assertSee('Total paid including this receipt')
            ->assertSee('Outstanding after this payment')->assertSee('Paid on this receipt')->assertSee('70.01')
            ->assertSee('receipt-title-head')->assertDontSee('class="doc-amount"', false)
            ->assertDontSee('Applied to installments');
        $this->payment('20.00');
        $service->changeDiscount($this->enrollment->fresh(), '0', $this->admin, 'Additional student discount', null, 2500);
        $service->reverse($payment, $this->admin, 'Wrong payment reference');
        $this->assertSame($expected, $payment->fresh()->receipt_details['fee_summary']);
        $this->get('/payments/'.$payment->id)->assertOk()->assertSee('70.01')->assertSee('Reversed');
    }

    public function test_overpayment_rejected_without_any_financial_side_effect(): void
    {
        try {
            $this->payment('100.02');
            $this->fail('Overpayment must fail.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount', $exception->errors());
        }
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('payment_allocations', 0);
        $this->assertSame('0.00', $this->enrollment->fresh()->paid_amount);
    }

    public function test_full_reversal_restores_debt_and_does_not_edit_original_receipt(): void
    {
        $payment = $this->payment('100.01');
        $original = $payment->fresh()->getAttributes();
        app(PaymentService::class)->reverse($payment, $this->admin, 'Recorded against wrong agreement');
        $this->assertSame($original, $payment->fresh()->getAttributes());
        $this->assertSame('0.00', $this->enrollment->fresh()->paid_amount);
        $this->assertSame(3, $this->enrollment->feeInstallments()->where('status', 'pending')->count());
        $this->assertDatabaseCount('payment_allocations', 3);
        try {
            app(PaymentService::class)->reverse($payment, $this->admin, 'Duplicate correction');
            $this->fail('Duplicate reversal must fail.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment', $exception->errors());
        }
        $this->assertDatabaseCount('payment_reversals', 1);
        $this->payment('100.01');
        $this->assertSame('100.01', $this->enrollment->fresh()->paid_amount);
    }

    public function test_receipt_is_self_only_for_students_and_not_available_to_teachers(): void
    {
        $payment = $this->payment('10.00');
        $this->actingAs($this->student)->get('/payments/'.$payment->id)->assertOk()->assertSee($payment->receipt_number);
        $other = User::factory()->create(['role' => 'student', 'is_active' => true]);
        $this->actingAs($other)->get('/payments/'.$payment->id)->assertForbidden();
        $teacher = User::factory()->create(['role' => 'teacher', 'is_active' => true]);
        $this->actingAs($teacher)->get('/payments/'.$payment->id)->assertForbidden();
        $this->actingAs($this->student)->post('/payments/'.$payment->id.'/reverse', ['reason' => 'Not allowed'])->assertForbidden();
    }

    public function test_receipt_uses_existing_uploaded_logo_with_document_priority_and_missing_file_fallback(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        $payment = $this->payment('10.00');
        $uri = '/payments/'.$payment->id;
        $this->get($uri)->assertOk()->assertDontSee('class="document-brand-logo"', false);

        foreach (['sidebar_logo', 'institute_logo', 'document_logo'] as $key) {
            $disk->put('settings/'.$key.'.png', $key);
            \App\Models\Setting::create(['key' => $key, 'value' => 'settings/'.$key.'.png', 'label' => $key]);
            $this->get($uri)->assertOk()->assertSee('class="document-brand-logo"', false)
                ->assertSee('data:image/png;base64,'.base64_encode($key), false);
        }
        $disk->delete('settings/document_logo.png');
        $this->get($uri)->assertOk()->assertSee('data:image/png;base64,'.base64_encode('institute_logo'), false);
        $disk->delete('settings/institute_logo.png');
        $this->get($uri)->assertOk()->assertSee('data:image/png;base64,'.base64_encode('sidebar_logo'), false);
        $disk->delete('settings/sidebar_logo.png');
        $this->get($uri)->assertOk()->assertDontSee('class="document-brand-logo"', false);
    }

    public function test_old_installment_endpoint_uses_ledger_and_requires_submission_key(): void
    {
        $installment = $this->enrollment->feeInstallments()->first();
        $this->postJson('/fees/'.$installment->id.'/pay', ['payment_method' => 'cash'])->assertUnprocessable();
        $this->post('/fees/'.$installment->id.'/pay', ['payment_method' => 'cash', 'submission_key' => (string) Str::uuid()])->assertRedirect();
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame($installment->amount, $this->enrollment->fresh()->paid_amount);
    }

    public function test_legacy_mismatch_blocks_collection_and_saved_receipts_are_immutable(): void
    {
        $this->enrollment->update(['paid_amount' => '1.00']);
        try {
            $this->payment('10.00');
            $this->fail('Unreconciled account must fail.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('enrollment', $exception->errors());
        }
        $this->enrollment->update(['paid_amount' => 0]);
        $payment = $this->payment('10.00');
        $this->expectException(\LogicException::class);
        $payment->update(['amount' => '20.00']);
    }

    public function test_collection_report_keeps_original_date_and_subtracts_reversal_on_reversal_date(): void
    {
        $previous = today()->subMonthNoOverflow();
        $this->travelTo($previous->copy()->day(5)->setTime(9, 0));
        $payment = $this->payment('10.00');
        $this->travelBack();
        app(PaymentService::class)->reverse($payment, $this->admin, 'Wrong payment reference');
        $this->get('/fees/reports?year='.$previous->year.'&month='.$previous->month)->assertOk()->assertViewHas('net', '10.00');
        $this->get('/fees/reports?year='.today()->year.'&month='.today()->month)
            ->assertOk()->assertViewHas('net', '-10.00');
    }
}
