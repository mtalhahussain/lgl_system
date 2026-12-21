<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\BranchCourseFee;
use App\Models\Course;
use App\Models\Payment;
use App\Models\User;
use App\Services\EnrollmentService;
use App\Services\FeeReminderService;
use App\Services\PaymentService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class BranchFinanceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $main;

    private Branch $isb;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->main = Branch::sole();
        $this->isb = Branch::create(['name' => 'Islamabad', 'code' => 'ISB', 'address' => 'F-8 Markaz', 'phone' => '0511234567']);
        $this->course = Course::create(['name' => 'German A1', 'level' => 'A1', 'total_fee' => '100.00',
            'teacher_per_student_amount' => 0, 'duration_weeks' => 12, 'is_active' => true]);
    }

    /** @return array{0: User, 1: Batch} */
    private function studentAndBatch(Branch $branch, string $suffix): array
    {
        $teacher = User::factory()->create(['role' => 'teacher', 'is_active' => true]);
        $student = User::factory()->create(['role' => 'student', 'is_active' => true, 'name' => 'Student '.$suffix]);
        $teacher->forceFill(['branch_id' => $branch->id])->save();
        $student->forceFill(['branch_id' => $branch->id])->save();
        $batch = Batch::forceCreate(['course_id' => $this->course->id, 'teacher_id' => $teacher->id, 'name' => 'Batch '.$suffix,
            'start_date' => today(), 'status' => 'ongoing', 'max_students' => 10, 'branch_id' => $branch->id]);

        return [$student, $batch];
    }

    private function workIn(Branch $branch): void
    {
        $this->actingAs($this->admin)->post(route('branch-context.switch'), ['branch' => (string) $branch->id]);
    }

    public function test_admin_sets_branch_level_fees_used_by_new_admissions_only(): void
    {
        $this->workIn($this->main);
        $this->get(route('branches.edit', $this->isb))->assertOk()->assertSee('Level fees')->assertSee('German A1 (A1)');
        $form = ['name' => 'Islamabad', 'code' => 'ISB', 'fees_shown' => '1', 'fees' => [$this->course->id => '150.50']];
        $this->put(route('branches.update', $this->isb), $form)->assertRedirect(route('branches.index'));
        $this->assertSame('150.50', (string) BranchCourseFee::sole()->total_fee);
        $this->assertSame(1, AuditLog::where('action', 'branch.fees_updated')->count());
        $this->assertSame('150.50', $this->course->feeFor($this->isb->id));
        $this->assertSame('100.00', $this->course->feeFor($this->main->id));
        $this->assertSame('100.00', $this->course->feeFor(null));

        [$isbStudent, $isbBatch] = $this->studentAndBatch($this->isb, 'ISB');
        [$mainStudent, $mainBatch] = $this->studentAndBatch($this->main, 'MAIN');
        $isbAdmission = app(EnrollmentService::class)->enrollStudent($isbStudent->id, $isbBatch->id, 0, 1);
        $mainAdmission = app(EnrollmentService::class)->enrollStudent($mainStudent->id, $mainBatch->id, 0, 1);
        $this->assertSame(['150.50', '100.00'], [(string) $isbAdmission->total_fee, (string) $mainAdmission->total_fee]);
        $this->assertSame(15050, Money::minor((string) $isbAdmission->feeInstallments()->sum('amount')));

        // Changing the fee later keeps existing admissions; blank restores the default.
        $this->put(route('branches.update', $this->isb), ['fees' => [$this->course->id => '']] + $form)->assertRedirect();
        $this->assertSame(0, BranchCourseFee::count());
        $this->assertSame('150.50', (string) $isbAdmission->fresh()->total_fee);

        $this->put(route('branches.update', $this->isb), ['fees' => [$this->course->id => '-5']] + $form)->assertSessionHasErrors('fees.'.$this->course->id);
    }

    public function test_new_receipts_carry_the_branch_code_and_branch_contact(): void
    {
        [$student, $batch] = $this->studentAndBatch($this->isb, 'ISB');
        $admission = app(EnrollmentService::class)->enrollStudent($student->id, $batch->id, 0, 1);
        $this->workIn($this->isb);
        $payment = app(PaymentService::class)->pay($admission->id, '40.00', 'cash', (string) Str::uuid(), $this->admin);
        $this->assertStringStartsWith('ISB-LGL-', $payment->receipt_number);
        $this->assertSame('Islamabad', $payment->receipt_details['branch']['name']);
        $this->get(route('payments.show', $payment))->assertOk()->assertSee('Islamabad · F-8 Markaz · 0511234567');

        // Issued receipts keep their branch details after the branch is edited.
        $this->isb->update(['phone' => '0519999999']);
        $this->get(route('payments.show', $payment))->assertOk()->assertSee('0511234567');
    }

    public function test_fee_screens_reports_and_receipts_stay_within_the_working_branch(): void
    {
        $payments = [];
        foreach (['main' => $this->main, 'isb' => $this->isb] as $key => $branch) {
            [$student, $batch] = $this->studentAndBatch($branch, strtoupper($key));
            $admission = app(EnrollmentService::class)->enrollStudent($student->id, $batch->id, 0, 1);
            $payments[$key] = Payment::find(app(PaymentService::class)->pay($admission->id, $key === 'main' ? '11.00' : '77.00',
                'cash', (string) Str::uuid(), $this->admin)->id);
        }

        $this->workIn($this->main);
        $this->get(route('fees.index'))->assertOk()->assertSee('Student MAIN')->assertDontSee('Student ISB');
        $csv = $this->get(route('fees.reports', ['export' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString($payments['main']->receipt_number, $csv);
        $this->assertStringNotContainsString($payments['isb']->receipt_number, $csv);
        $this->get(route('fees.reports'))->assertOk()->assertDontSee($payments['isb']->receipt_number);
        $this->get(route('payments.show', $payments['isb']))->assertNotFound();
        $this->get(route('payments.show', $payments['main']))->assertOk();

        $this->workIn($this->isb);
        $this->get(route('payments.show', $payments['isb']))->assertOk();
    }

    public function test_reminders_name_the_branch_only_when_several_are_active(): void
    {
        [, $batch] = $this->studentAndBatch($this->isb, 'ISB');
        $this->assertSame(institute_name().' (Islamabad)', FeeReminderService::bodyParams('A', '10', today(), $batch)[4]);
        $this->isb->update(['is_active' => false]);
        $this->assertSame(institute_name(), FeeReminderService::bodyParams('A', '10', today(), $batch)[4]);
    }
}
