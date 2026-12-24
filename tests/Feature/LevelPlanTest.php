<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\LevelPlan;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\SystemNotification;
use App\Services\EnrollmentService;
use App\Services\LevelPlanService;
use App\Services\PaymentService;
use App\Support\EnrollmentLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class LevelPlanTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private array $batches = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($this->admin);
        $teacher = User::factory()->create(['role' => 'teacher', 'is_active' => true]);
        foreach (['A1' => ['German for Beginners', '100.00'], 'A2' => ['German Elementary', '100.00'], 'B1' => ['German Intermediate', '200.00']] as $level => [$name, $fee]) {
            $course = Course::create(['name' => $name, 'level' => $level, 'total_fee' => $fee, 'teacher_per_student_amount' => 0,
                'duration_weeks' => 8, 'is_active' => true]);
            $this->batches[$level] = Batch::create(['name' => $level.' batch', 'course_id' => $course->id, 'teacher_id' => $teacher->id,
                'start_date' => $level === 'A1' ? today()->subMonth() : today()->addMonth(), 'end_date' => today()->addMonths(2),
                'status' => $level === 'A1' ? 'ongoing' : 'upcoming', 'max_students' => 10]);
        }
    }

    private function register(array $extra = []): TestResponse
    {
        return $this->post('/students', $extra + ['name' => 'Plan Learner', 'email' => 'plan@example.com', 'phone' => '03001234567',
            'address' => 'Karachi', 'batch_id' => $this->batches['A1']->id, 'installments' => 1, 'multi_level' => 1,
            'plan_target_level' => 'B1', 'plan_price' => '300', 'plan_payment_mode' => 'per_level']);
    }

    public function test_unassigned_installment_plan_records_payments_now_and_assignment_preserves_every_record(): void
    {
        $this->register(['batch_id' => '', 'plan_start_level' => 'A1', 'admission_fee' => '20', 'payment_choice_required' => '1',
            'schedule' => [['amount' => '30.00', 'due_date' => today()->toDateString()], ['amount' => '45.00', 'due_date' => today()->addDays(13)->toDateString()]],
            'received_fee' => '30', 'received_admission_fee' => '20', 'received_method' => 'cash', 'received_key' => 'pending-installment-001'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $plan = LevelPlan::sole();
        $row = Enrollment::sole();
        $this->assertNull($row->batch_id);
        $this->assertSame('45.00', $row->remaining_fee);
        $this->assertSame(0, $row->charges()->sole()->dueMinor());
        $this->assertDatabaseCount('payments', 2);
        $schedule = $row->feeInstallments()->orderBy('id')->get()->map->getAttributes()->all();
        $receipts = Payment::orderBy('id')->get()->map->getAttributes()->all();
        $url = EnrollmentLink::detail($row);
        $this->get($url)->assertOk()->assertSee('Assign first batch')->assertSee('Awaiting batch');
        $this->get('/fees')->assertOk()->assertSee('Plan Learner');
        $this->get('/fees/reports?year='.today()->year.'&month='.today()->month.'&course_id='.$row->course_id)->assertOk();
        $this->get('/level-plans')->assertOk()->assertSee('Awaiting first batch');
        $this->post(route('level-plans.next', $plan), ['batch_id' => $this->batches['A2']->id])->assertSessionHasErrors('batch_id');
        $this->post(route('level-plans.next', $plan), ['batch_id' => $this->batches['A1']->id])->assertSessionHasNoErrors();
        $this->assertSame($this->batches['A1']->id, $row->fresh()->batch_id);
        $this->assertSame($schedule, $row->feeInstallments()->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame($receipts, Payment::orderBy('id')->get()->map->getAttributes()->all());
        $this->assertDatabaseCount('enrollments', 1);
        $this->assertDatabaseCount('enrollment_charges', 1);
        $this->post(route('enrollments.assign-batch', $row), ['batch_id' => $this->batches['A1']->id])->assertSessionHasErrors('batch_id');
    }

    public function test_unassigned_upfront_plan_records_full_package_and_admission_payments_before_batch(): void
    {
        $this->register(['batch_id' => '', 'plan_start_level' => 'A1', 'plan_payment_mode' => 'upfront', 'admission_fee' => '15',
            'received_fee' => '300', 'received_admission_fee' => '15', 'received_method' => 'bank', 'received_key' => 'pending-upfront-key001'])
            ->assertSessionHasNoErrors();
        $plan = LevelPlan::sole();
        $this->assertDatabaseCount('enrollments', 1);
        $this->assertDatabaseCount('enrollment_charges', 2);
        $this->assertDatabaseCount('payments', 2);
        $charge = app(LevelPlanService::class)->packageCharge($plan);
        $this->assertSame(0, $charge->dueMinor());
        $payment = Payment::where('enrollment_charge_id', $charge->id)->sole();
        $this->assertSame('Awaiting batch', $payment->receipt_details['batch_name']);
        $this->get(route('payments.show', $payment))->assertOk();
        $anotherCourse = Course::create(['name' => 'Another German A1', 'level' => 'A1', 'total_fee' => '130', 'teacher_per_student_amount' => 0, 'duration_weeks' => 8, 'is_active' => true]);
        $anotherBatch = Batch::create(['name' => 'Alternative A1', 'course_id' => $anotherCourse->id, 'teacher_id' => $this->batches['A1']->teacher_id,
            'start_date' => today(), 'end_date' => today()->addMonth(), 'status' => 'ongoing', 'max_students' => 10]);
        $this->post(route('level-plans.next', $plan), ['batch_id' => $anotherBatch->id])->assertSessionHasNoErrors();
        $this->assertSame($anotherBatch->id, Enrollment::sole()->batch_id);
        $this->assertDatabaseCount('payments', 2);
        $this->assertDatabaseCount('enrollment_charges', 2);
        $this->assertSame('Awaiting batch', $payment->fresh()->receipt_details['batch_name']);
    }

    public function test_unassigned_plan_requires_valid_schedule_and_rolls_back_failed_payment(): void
    {
        $base = ['batch_id' => '', 'plan_start_level' => 'A1', 'payment_choice_required' => '1'];
        $this->register($base)->assertSessionHasErrors('schedule');
        $this->assertDatabaseCount('level_plans', 0);
        $this->register($base + ['schedule' => [['amount' => '30', 'due_date' => today()->toDateString()], ['amount' => '45', 'due_date' => today()->addDays(10)->toDateString()]],
            'received_fee' => '76', 'received_method' => 'cash', 'received_key' => 'overpaid-pending-key01'])->assertSessionHasErrors();
        $this->assertDatabaseCount('enrollments', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseMissing('users', ['email' => 'plan@example.com']);
    }

    public function test_unassigned_upfront_plan_can_be_cancelled_but_cannot_then_assign(): void
    {
        $this->register(['batch_id' => '', 'plan_payment_mode' => 'upfront'])->assertSessionHasNoErrors();
        $plan = LevelPlan::sole();
        $this->assertSame('A1', $plan->from_level);
        $this->patch(route('level-plans.cancel', $plan), ['cancel_reason' => 'No longer needed'])->assertSessionHasNoErrors();
        $this->post(route('enrollments.assign-batch', Enrollment::sole()), ['batch_id' => $this->batches['A1']->id])->assertSessionHasErrors('batch_id');
        $this->assertNull(Enrollment::sole()->batch_id);
    }

    public function test_older_pending_plan_can_prepare_fees_and_collect_without_batch(): void
    {
        $student = User::factory()->create(['role' => 'student', 'is_active' => true]);
        $plan = LevelPlan::create(['student_id' => $student->id, 'course_name' => 'German', 'from_level' => 'A1', 'to_level' => 'A2',
            'price' => '150.00', 'payment_mode' => 'upfront', 'status' => 'active', 'pending_admission_fee' => '12',
            'shares' => ['A1' => ['course_id' => $this->batches['A1']->course_id, 'share' => '75.00'], 'A2' => ['course_id' => $this->batches['A2']->course_id, 'share' => '75.00']]]);
        $this->get('/level-plans')->assertOk()->assertSee('Set fees now');
        $this->post(route('level-plans.prepare', $plan))->assertSessionHasNoErrors();
        $row = Enrollment::sole();
        $this->assertNull($row->batch_id);
        $this->assertDatabaseCount('enrollment_charges', 2);
        $charge = app(LevelPlanService::class)->packageCharge($plan);
        app(PaymentService::class)->payCharge($charge->id, '150', 'cash', 'legacy-plan-payment-001', $this->admin);
        $this->assertSame(0, $charge->fresh()->dueMinor());
        $this->post(route('level-plans.prepare', $plan))->assertSessionHasErrors('plan');
        $this->assertDatabaseCount('enrollments', 1);
    }

    private function completeA1(): void
    {
        $batch = $this->batches['A1'];
        $batch->update(['status' => 'completed']);
        $batch->syncEnrollmentStatuses($this->admin->id);
    }

    public function test_per_level_plan_admits_each_next_level_at_its_share_after_batch_completion(): void
    {
        Notification::fake();
        $this->get('/students/create')->assertOk()->assertSee('Admission type')->assertSee('id="admission_type_plan"', false)
            ->assertSee('name="plan_price"', false)->assertSee('Multi-level fee summary')->assertSee('data-plan-catalogue=', false)->assertSee('Full Now')
            ->assertSee('id="plan_mode_package"', false)->assertDontSee('plan_mode_per_level')->assertDontSee('Level-wise installments');
        $this->register(['admission_fee' => '20', 'payment_choice_required' => '1', 'discount_amount' => '5',
            'schedule' => [['amount' => '37.50', 'due_date' => today()->toDateString()],
                ['amount' => '37.50', 'due_date' => today()->addDays(11)->toDateString()]]])->assertSessionHasNoErrors();
        $plan = LevelPlan::sole();
        $this->assertSame(['A1', 'A2', 'B1'], $plan->levels());
        $this->assertSame(['75.00', '75.00', '150.00'], array_column($plan->shares, 'share'));
        $first = Enrollment::sole();
        $this->assertSame([$plan->id, '100.00', '25.00', '75.00'], [$first->level_plan_id, $first->total_fee, $first->discount_amount, $first->remaining_fee]);
        $this->assertCount(2, $first->feeInstallments);
        $this->assertSame('admission', $first->charges()->sole()->type);
        $this->assertFalse($plan->fresh()->isNextDue());
        $this->get('/level-plans?status=active')->assertOk()->assertSee('Plan Learner')
            ->assertSee(User::findOrFail($plan->student_id)->student_id);
        $this->get('/level-plans')->assertOk()->assertSee('No student is waiting for the next level.');

        $this->completeA1();
        Notification::assertSentTo($this->admin, SystemNotification::class);
        $this->assertTrue($plan->fresh()->isNextDue());
        $this->get('/level-plans')->assertOk()->assertSee('Plan Learner')->assertSee('Add to A2')->assertSee('A2 batch');
        $this->post('/level-plans/'.$plan->id.'/next', ['batch_id' => $this->batches['B1']->id])->assertSessionHasErrors('batch_id');
        $this->post('/level-plans/'.$plan->id.'/next', ['batch_id' => $this->batches['A2']->id, 'installments' => 3])->assertRedirect();
        $second = Enrollment::whereBatchId($this->batches['A2']->id)->sole();
        $this->assertSame([$plan->id, '75.00'], [$second->level_plan_id, $second->remaining_fee]);
        $this->assertCount(3, $second->feeInstallments);
        $this->assertCount(0, $second->charges);
        $this->assertFalse($plan->fresh()->isNextDue());
        $this->post('/level-plans/'.$plan->id.'/next', ['batch_id' => $this->batches['A2']->id])->assertSessionHasErrors('batch_id');
        $this->get('/students/'.$second->student_id.'?admission='.$second->id)->assertOk()->assertSee('Part of multi-level plan A1 to B1')
            ->assertDontSee('Edit discount');
    }

    public function test_upfront_plan_is_one_package_charge_and_later_levels_have_no_new_fee(): void
    {
        $this->register(['plan_payment_mode' => 'upfront'])->assertSessionHasNoErrors();
        $plan = LevelPlan::sole();
        $first = Enrollment::sole();
        $this->assertSame('0.00', $first->remaining_fee);
        $charge = $first->charges()->sole();
        $this->assertSame(['plan', '300.00'], [$charge->type, $charge->amount]);
        $payment = app(PaymentService::class)->payCharge($charge->id, '300', 'cash', str_repeat('u', 20), $this->admin);
        $this->get('/payments/'.$payment->id)->assertOk()->assertSee('Multi-level package Receipt');
        $this->get('/fees/reports')->assertOk()
            ->assertViewHas('kpis', fn ($items) => collect($items)->firstWhere('label', 'Multi-level packages')['value'] === currency_format('300.00')
                && collect($items)->firstWhere('label', 'Level fees')['value'] === currency_format('0.00'));

        $this->completeA1();
        $this->post('/level-plans/'.$plan->id.'/next', ['batch_id' => $this->batches['A2']->id])->assertRedirect();
        $second = Enrollment::whereBatchId($this->batches['A2']->id)->sole();
        $this->assertSame(['0.00', 0], [$second->remaining_fee, $second->charges()->count()]);
    }

    public function test_plan_validation_guards_and_cancellation(): void
    {
        $this->register(['plan_price' => '400.01'])->assertSessionHasErrors('plan_price');
        $this->register(['plan_target_level' => 'A1'])->assertSessionHasErrors('plan_target_level');
        $this->register(['plan_target_level' => 'C1'])->assertSessionHasErrors('plan_target_level');
        $this->assertSame(0, User::where('email', 'plan@example.com')->count());

        $this->register()->assertSessionHasNoErrors();
        $plan = LevelPlan::sole();
        $first = Enrollment::sole();
        $this->expectValidation(fn () => app(PaymentService::class)->changeDiscount($first, '10', $this->admin, 'Try a discount'));
        try {
            $evening = $this->batches['A1']->replicate();
            $evening->name = 'A1 evening';
            $evening->save();
            app(EnrollmentService::class)->transferStudent($first->id, $evening->id, chargeMinor: 100);
            $this->fail('Transfer charge accepted on a plan admission.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('No transfer charge', $exception->getMessage());
        }
        $this->completeA1();
        $this->patch('/level-plans/'.$plan->id.'/cancel', ['cancel_reason' => 'Moving abroad'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $plan->fresh()->status);
        $this->post('/level-plans/'.$plan->id.'/next', ['batch_id' => $this->batches['A2']->id])->assertSessionHasErrors('batch_id');
        $this->get('/level-plans?status=cancelled')->assertOk()->assertSee('Moving abroad');
    }

    public function test_plan_closes_when_final_level_batch_completes(): void
    {
        $this->register(['plan_target_level' => 'A2', 'plan_price' => '150'])->assertSessionHasNoErrors();
        $plan = LevelPlan::sole();
        $this->completeA1();
        $this->post('/level-plans/'.$plan->id.'/next', ['batch_id' => $this->batches['A2']->id])->assertRedirect();
        $this->batches['A2']->update(['status' => 'completed']);
        $this->batches['A2']->syncEnrollmentStatuses($this->admin->id);
        $this->assertSame('completed', $plan->fresh()->status);
    }

    public function test_cancelling_upfront_plan_reduces_charge_and_refund_is_optional(): void
    {
        $this->register(['plan_payment_mode' => 'upfront'])->assertSessionHasNoErrors();
        $plan = LevelPlan::sole();
        $first = Enrollment::sole();
        $charge = $first->charges()->sole();
        $payment = app(PaymentService::class)->payCharge($charge->id, '300', 'cash', str_repeat('p', 20), $this->admin);
        $this->get('/level-plans?status=active')->assertOk()->assertSee('Refund (optional, up to '.currency_format('225.00').')', false);
        $cancel = fn (array $extra) => $this->patch('/level-plans/'.$plan->id.'/cancel', $extra + ['cancel_reason' => 'Moving abroad', 'submission_key' => str_repeat('r', 20)]);
        $cancel(['refund_amount' => '225.01', 'refund_method' => 'bank'])->assertSessionHasErrors('refund_amount');
        $cancel(['refund_amount' => '100'])->assertSessionHasErrors('refund_method');
        $this->assertSame('active', $plan->fresh()->status);
        $cancel(['refund_amount' => '225', 'refund_method' => 'bank'])->assertSessionHasNoErrors();
        $charge = $charge->fresh();
        $this->assertSame(['cancelled', '225.00', 0], [$plan->fresh()->status, $charge->reduced_amount, $charge->dueMinor()]);
        $refund = $charge->refunds()->sole();
        $this->assertSame('225.00', $refund->amount);
        $this->assertSame('0.00', $first->fresh()->refunded_amount);
        app(PaymentService::class)->assertReconciled($first->fresh());
        $this->get('/refunds/'.$refund->id)->assertOk()->assertSee('Multi-level package Refund Slip');
        $this->expectValidation(fn () => app(PaymentService::class)->reverse($payment, $this->admin, 'Wrong receipt entered'));
        $this->get('/fees/reports')->assertOk()
            ->assertViewHas('kpis', fn ($items) => collect($items)->firstWhere('label', 'Multi-level packages')['value'] === currency_format('75.00'));
    }

    public function test_cancelling_unpaid_upfront_plan_without_refund_leaves_only_used_levels_due(): void
    {
        $this->register(['plan_payment_mode' => 'upfront'])->assertSessionHasNoErrors();
        $plan = LevelPlan::sole();
        $this->patch('/level-plans/'.$plan->id.'/cancel', ['cancel_reason' => 'Changed plans'])->assertSessionHasNoErrors();
        $charge = Enrollment::sole()->charges()->sole();
        $this->assertSame([7500, 0], [$charge->dueMinor(), $charge->refunds()->count()]);
    }

    private function packageSchedule(array $amounts = ['100', '100', '100']): array
    {
        return array_map(fn ($amount, $index) => ['amount' => $amount, 'due_date' => today()->addDays($index * 3)->toDateString()], $amounts, array_keys($amounts));
    }

    public function test_package_installments_cover_the_whole_price_with_dates_in_one_month(): void
    {
        $this->register(['plan_payment_mode' => 'package', 'payment_choice_required' => '1', 'schedule' => $this->packageSchedule(['100', '100', '99.99'])])
            ->assertSessionHasErrors(['schedule' => 'Installments total '.currency_format('299.99').' but must total '.currency_format('300.00').' ('.currency_format('0.01').' short).']);
        $this->register(['plan_payment_mode' => 'package'])->assertSessionHasErrors('schedule');
        $this->assertDatabaseCount('level_plans', 0);

        $this->register(['plan_payment_mode' => 'package', 'payment_choice_required' => '1', 'schedule' => $this->packageSchedule()])->assertSessionHasNoErrors();
        $plan = LevelPlan::sole();
        $first = Enrollment::sole();
        $charge = $first->charges()->sole();
        $this->assertSame(['package', '0.00', '300.00', 3], [$plan->payment_mode, $first->remaining_fee, $charge->amount, $charge->installments->count()]);
        // The column is VARCHAR(10); SQLite does not enforce it.
        foreach (array_keys(LevelPlan::MODES) as $mode) {
            $this->assertLessThanOrEqual(10, strlen($mode));
        }

        // The zero level fee must not make an unpaid package look paid.
        $this->get('/fees')->assertOk()->assertSee('Collect payment')->assertDontSee('id="amount_'.$first->id.'"', false)
            ->assertSeeInOrder(['Plan Learner', today()->format('d M Y'), '>due</span>', 'Multi-level package installments'], false)
            ->assertDontSee('>paid</span>', false);

        $this->assertStringContainsString('300.00,0.00,300.00,'.today()->toDateString(), $this->get('/fees?export=csv')->assertOk()->streamedContent());

        // A payment larger than one installment settles the earliest due dates first.
        app(PaymentService::class)->payCharge($charge->id, '150', 'cash', str_repeat('k', 20), $this->admin);
        $this->assertSame([0, 5000, 10000], $charge->fresh()->scheduleRows()->pluck('outstanding')->all());
        $this->get(EnrollmentLink::detail($first))->assertOk()->assertSee('Multi-level package installments')->assertSee('value="50.00"', false);
        $this->get('/fees')->assertOk()->assertSee('Multi-level package installments');

        $this->get('/fees')->assertSeeInOrder(['Multi-level package', currency_format('300.00'), currency_format('150.00'), '<strong>'.currency_format('150.00').'</strong>'], false);

        $this->travel(4)->days();
        $this->assertSame([5000, 5000, 15000], [$charge->fresh()->overdueMinor(), app(\App\Services\OverviewService::class)->chargeDues()['overdue'], $charge->fresh()->dueMinor()]);
        $this->get('/fees')->assertOk()->assertSeeInOrder(['Plan Learner', '>overdue</span>', 'Multi-level package installments'], false);
        $this->travelBack();
        app(PaymentService::class)->payCharge($charge->id, '150', 'cash', str_repeat('m', 20), $this->admin);
        $this->assertNull($charge->fresh()->nextDueDate());
        $this->get('/fees')->assertOk()->assertSeeInOrder(['Plan Learner', '>paid</span>', 'Multi-level package installments'], false)->assertSee('No level fee to collect.');

        $this->completeA1();
        $this->post('/level-plans/'.$plan->id.'/next', ['batch_id' => $this->batches['A2']->id])->assertSessionHasNoErrors();
        $second = Enrollment::whereBatchId($this->batches['A2']->id)->sole();
        $this->assertSame(['0.00', 0], [$second->remaining_fee, $second->charges()->count()]);
    }

    public function test_ledger_sorts_by_outstanding_including_the_package(): void
    {
        $this->register(['plan_payment_mode' => 'package', 'payment_choice_required' => '1', 'admission_fee' => '500', 'schedule' => $this->packageSchedule()])
            ->assertSessionHasNoErrors();
        $package = Enrollment::sole();
        $this->register(['name' => 'Single Learner', 'email' => 'single@example.com', 'multi_level' => 0])->assertSessionHasNoErrors();
        $single = Enrollment::whereKeyNot($package->id)->sole();
        $order = fn (string $sort) => $this->get('/fees?sort='.$sort)->assertOk()->viewData('enrollments')->pluck('id')->all();
        $this->assertSame([[$package->id, $single->id], [$single->id, $package->id]], [$order('balance&dir=desc'), $order('balance')]);
        // The admission fee stays beside the package amount.
        $this->assertSame([30000, 50000], [$package->fresh()->ledgerTotals()['outstanding'], $package->fresh()->ledgerTotals()['other_due']]);

        // 50 left on the package is now below the 100 level fee; a reversal restores the whole balance.
        $charge = $package->charges()->where('type', 'plan')->sole();
        $payment = app(PaymentService::class)->payCharge($charge->id, '250', 'cash', str_repeat('s', 20), $this->admin);
        $this->assertSame([$single->id, $package->id], $order('balance&dir=desc'));
        app(PaymentService::class)->reverse($payment, $this->admin, 'Wrong amount');
        $this->assertSame([$package->id, $single->id], $order('balance&dir=desc'));
    }

    public function test_package_installments_without_batch_and_cancellation_drops_the_latest_dues(): void
    {
        $this->register(['batch_id' => '', 'plan_payment_mode' => 'package', 'payment_choice_required' => '1', 'schedule' => $this->packageSchedule(['50', '50', '200'])])
            ->assertSessionHasNoErrors();
        $charge = Enrollment::sole()->charges()->sole();
        $this->patch('/level-plans/'.LevelPlan::sole()->id.'/cancel', ['cancel_reason' => 'Changed plans'])->assertSessionHasNoErrors();
        $this->assertSame([5000, 2500, 0], $charge->fresh()->scheduleRows()->pluck('outstanding')->all());
        $this->get('/level-plans?status=cancelled')->assertOk()->assertSee('<span class="cell-sub">Installments</span>', false);
    }

    public function test_later_level_accepts_custom_installments_for_its_share(): void
    {
        $this->register()->assertSessionHasNoErrors();
        $plan = LevelPlan::sole();
        $this->completeA1();
        $this->get('/level-plans')->assertOk()->assertSee('Custom amounts and dates')->assertSee('data-schedule-required="7500"', false)->assertSee('+ Add installment');
        $next = fn (array $amounts) => $this->post('/level-plans/'.$plan->id.'/next', ['batch_id' => $this->batches['A2']->id, 'installments' => 1,
            'schedule' => $this->packageSchedule($amounts) + [5 => ['amount' => '', 'due_date' => '']]]);
        $next(['40', '40'])->assertSessionHasErrors('schedule');
        $next(['25', '50'])->assertSessionHasNoErrors();
        $this->assertSame(['25.00', '50.00'], Enrollment::whereBatchId($this->batches['A2']->id)->sole()->feeInstallments()->orderBy('due_date')->pluck('amount')->all());
    }

    private function expectValidation(callable $call): void
    {
        try {
            $call();
            $this->fail('Expected a validation error.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }
}
