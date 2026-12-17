<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\LevelPlan;
use App\Models\User;
use App\Notifications\SystemNotification;
use App\Services\EnrollmentService;
use App\Services\PaymentService;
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
            ->assertSee('name="plan_price"', false)->assertSee('Full price now');
        $this->register(['admission_fee' => '20', 'installments' => 2, 'discount_amount' => '5'])->assertSessionHasNoErrors();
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
