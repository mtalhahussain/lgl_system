<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\LevelPlan;
use App\Models\Setting;
use App\Models\User;
use App\Services\EnrollmentService;
use App\Services\FeeReminderService;
use App\Services\OverviewService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ChargeFollowUpTest extends TestCase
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
        foreach (['A1' => '100.00', 'A2' => '100.00'] as $level => $fee) {
            $course = Course::create(['name' => 'German '.$level, 'level' => $level, 'total_fee' => $fee, 'teacher_per_student_amount' => 0,
                'duration_weeks' => 8, 'is_active' => true]);
            $this->batches[$level] = Batch::create(['name' => $level.' batch', 'course_id' => $course->id, 'teacher_id' => $teacher->id,
                'start_date' => today()->subWeek(), 'end_date' => today()->addMonths(2), 'status' => 'ongoing', 'max_students' => 10]);
        }
    }

    private function admit(array $extra = []): Enrollment
    {
        $this->post('/students', $extra + ['name' => 'Charge Learner', 'email' => 'charge@example.com', 'phone' => '03001234567',
            'address' => 'Karachi', 'batch_id' => $this->batches['A1']->id, 'installments' => 1, 'admission_fee' => '20'])->assertSessionHasNoErrors();

        return Enrollment::where('batch_id', $this->batches['A1']->id)->sole();
    }

    public function test_unpaid_charges_count_in_outstanding_overdue_and_ledger_balance_filter(): void
    {
        $row = $this->admit();
        $totals = app(OverviewService::class)->financialTotals();
        $this->assertSame(['120.00', '0.00'], [$totals['Outstanding'], $totals['Overdue']]);
        app(PaymentService::class)->pay($row->id, '100', 'cash', str_repeat('l', 20), $this->admin);
        $this->get('/fees?due=due')->assertOk()->assertSee('Charge Learner')->assertSee('charges');
        $this->get('/fees?due=paid')->assertOk()->assertViewHas('enrollments', fn ($rows) => $rows->total() === 0);

        $this->travel(1)->days();
        $totals = app(OverviewService::class)->financialTotals();
        $this->assertSame(['20.00', '20.00'], [$totals['Outstanding'], $totals['Overdue']]);
        $this->get('/fees?due=overdue')->assertOk()->assertSee('Charge Learner')
            ->assertViewHas('kpis', fn ($items) => collect($items)->firstWhere('label', 'Outstanding')['value'] === currency_format('20.00'));
    }

    public function test_whatsapp_reminders_include_charges_and_charge_only_balance_can_be_reminded(): void
    {
        config(['whatsapp.token' => 'test-token', 'whatsapp.phone_number_id' => '1234567890']);
        Setting::where('key', 'whatsapp_reminders_enabled')->update(['value' => '1']);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.TEST']]], 200)]);
        $row = $this->admit();
        $service = app(FeeReminderService::class);
        $first = $service->sendManual($row, $this->admin);
        $this->assertSame(currency_format('120.00'), $first->params[1]);

        app(PaymentService::class)->pay($row->id, '100', 'cash', str_repeat('l', 20), $this->admin);
        $second = $service->sendManual($row->fresh(), $this->admin);
        $this->assertNull($second->fee_installment_id);
        $this->assertSame(currency_format('20.00'), $second->params[1]);
        $this->expectException(ValidationException::class);
        $service->sendManual($row->fresh(), $this->admin);
    }

    public function test_package_installments_are_reminded_on_their_own_dates_with_only_what_is_due(): void
    {
        config(['whatsapp.token' => 'test-token', 'whatsapp.phone_number_id' => '1234567890']);
        Setting::where('key', 'whatsapp_reminders_enabled')->update(['value' => '1']);
        Setting::where('key', 'whatsapp_days_before')->update(['value' => '3']);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.TEST']]], 200)]);
        $row = $this->admit(['admission_fee' => '0', 'multi_level' => 1, 'plan_target_level' => 'A2', 'plan_price' => '150', 'plan_payment_mode' => 'package',
            'schedule' => [['amount' => '60', 'due_date' => today()->toDateString()], ['amount' => '90', 'due_date' => today()->addDays(3)->toDateString()]]]);
        $service = app(FeeReminderService::class);
        $this->assertSame(['sent' => 2, 'failed' => 0, 'skipped' => 0], $service->sendDue());
        $this->assertSame(['sent' => 0, 'failed' => 0, 'skipped' => 2], $service->sendDue());
        $amounts = \App\Models\WhatsappMessage::orderBy('id')->get()->mapWithKeys(fn ($message) => [$message->kind => $message->params[1]])->all();
        // The upcoming reminder also carries the 60 that is already due today.
        $this->assertEquals(['before_due' => currency_format('150.00'), 'due_today' => currency_format('60.00')], $amounts);

        app(PaymentService::class)->payCharge($row->charges()->sole()->id, '60', 'cash', str_repeat('m', 20), $this->admin);
        $manual = $service->sendManual($row->fresh(), $this->admin);
        $this->assertSame([currency_format('90.00'), today()->addDays(3)->format('d M Y')], [$manual->params[1], $manual->params[2]]);
    }

    public function test_charge_can_be_waived_or_reduced_but_not_below_paid(): void
    {
        $row = $this->admit();
        $charge = $row->charges()->sole();
        app(PaymentService::class)->payCharge($charge->id, '5', 'cash', str_repeat('c', 20), $this->admin);
        $this->get('/students/'.$row->student_id.'?admission='.$row->id)->assertOk()->assertSee('Additional discount')->assertSee('data-preview', false);
        $reduce = fn ($amount) => $this->patch('/enrollment-charges/'.$charge->id.'/reduce', [
            'charge_discount' => $amount, 'charge_reason' => 'Scholarship waiver', 'charge_action' => 'discount',
            'charge_revision' => 0, 'charge_paid' => 500,
        ]);
        $reduce('15.01')->assertSessionHasErrors('charge_discount');
        $reduce('0')->assertSessionHasErrors('charge_discount');
        $reduce('15')->assertSessionHasNoErrors();
        $reduce('15')->assertSessionHasErrors('charge_discount');
        $charge = $charge->fresh();
        $this->assertSame(['20.00', '15.00', 0], [$charge->amount, $charge->reduced_amount, $charge->dueMinor()]);
        $this->assertSame('5.00', AuditLog::where('action', 'charge.reduced')->sole()->changes['after_payable']);
        $this->assertSame('100.00', app(OverviewService::class)->financialTotals()['Outstanding']);
    }

    public function test_correcting_a_legacy_package_discount_restores_the_unpaid_installment_once(): void
    {
        $row = $this->admit(['admission_fee' => '0', 'multi_level' => 1, 'plan_target_level' => 'A2', 'plan_price' => '150', 'plan_payment_mode' => 'package',
            'schedule' => [['amount' => '60', 'due_date' => today()->toDateString()], ['amount' => '90', 'due_date' => today()->addDays(3)->toDateString()]]]);
        $charge = $row->charges()->sole();
        app(PaymentService::class)->payCharge($charge->id, '60', 'cash', str_repeat('z', 20), $this->admin);
        $charge->update(['reduced_amount' => '90.00']);
        $legacy = AuditLog::create(['actor_id' => $this->admin->id, 'action' => 'charge.reduced', 'subject_type' => 'enrollment_charge',
            'subject_id' => $charge->id, 'reason' => 'Mistaken waiver', 'changes' => ['before_payable' => '150.00', 'after_payable' => '60.00']]);
        $this->get('/students/'.$row->student_id.'?admission='.$row->id)->assertOk()->assertSee('Correct discount');
        $url = '/enrollment-charges/'.$charge->id.'/reduce';
        $data = ['charge_discount' => '0', 'charge_reason' => 'Undo mistaken waiver', 'charge_action' => 'correct',
            'charge_revision' => $legacy->id, 'charge_paid' => 6000];
        $this->patch($url, ['charge_paid' => 0] + $data)->assertSessionHasErrors('charge_discount');
        $this->patch($url, $data)->assertSessionHasNoErrors();
        $this->patch($url, $data)->assertSessionHasErrors('charge_discount');
        $charge = $charge->fresh();
        $this->assertSame([15000, 6000, 9000], [$charge->payableMinor(), $charge->keptMinor(), $charge->dueMinor()]);
        $this->assertSame([0, 9000], $charge->scheduleRows()->pluck('outstanding')->all());
        $this->assertSame($legacy->id, AuditLog::where('action', 'charge.discount_corrected')->sole()->changes['previous_adjustment_id']);
    }

    public function test_withdrawn_plan_student_is_listed_and_continues_plan_after_rejoining(): void
    {
        $row = $this->admit(['multi_level' => 1, 'plan_target_level' => 'A2', 'plan_price' => '150', 'plan_payment_mode' => 'per_level']);
        $plan = LevelPlan::sole();
        app(EnrollmentService::class)->dropStudent($row->id, today(), 'Family travel');
        $this->get('/level-plans?status=withdrawn')->assertOk()->assertSee('Charge Learner')->assertSee('Withdrawn from A1')->assertSee('Rejoin');
        $evening = $this->batches['A1']->replicate();
        $evening->name = 'A1 evening';
        $evening->save();
        $moved = app(EnrollmentService::class)->transferStudent($row->id, $evening->id, today()->toDateString(), expectedStatus: 'dropped');
        $this->assertSame($plan->id, $moved->level_plan_id);
        $this->assertNull($plan->fresh()->withdrawnAdmission());
        $this->get('/level-plans?status=withdrawn')->assertOk()->assertSee('No plan student is withdrawn.');
        $evening->update(['status' => 'completed']);
        $evening->syncEnrollmentStatuses($this->admin->id);
        $this->assertTrue($plan->fresh()->isNextDue());
    }
}
