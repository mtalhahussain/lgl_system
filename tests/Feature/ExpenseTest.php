<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\User;
use App\Services\EnrollmentService;
use App\Services\PaymentService;
use App\Services\ProfitLossService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/** U180: branch expenses (final, void only), categories, profit & loss and Staff permission. */
class ExpenseTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $main;

    private Branch $isb;

    private ExpenseCategory $rent;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00', config('app.timezone')));
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->main = Branch::sole();
        $this->isb = Branch::create(['name' => 'Islamabad', 'code' => 'ISB']);
        $this->rent = ExpenseCategory::where('name', 'Rent')->sole();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function workIn(Branch|string $branch): void
    {
        $this->actingAs($this->admin)->post(route('branch-context.switch'), ['branch' => $branch instanceof Branch ? (string) $branch->id : $branch]);
    }

    private function expense(array $values = []): array
    {
        return $values + ['expense_category_id' => $this->rent->id, 'spent_on' => '2026-12-10', 'amount' => '50000', 'method' => 'bank', 'paid_to' => 'Landlord'];
    }

    public function test_admin_records_and_voids_branch_expenses(): void
    {
        $this->workIn($this->isb);
        $this->get('/expenses/create')->assertOk()->assertSee('Recorded for Islamabad')->assertSee('Rent');
        $this->post('/expenses', $this->expense(['spent_on' => '2026-12-16']))->assertSessionHasErrors('spent_on');
        $this->post('/expenses', $this->expense(['amount' => '0']))->assertSessionHasErrors('amount');
        $this->post('/expenses', $this->expense(['amount' => '10.555']))->assertSessionHasErrors('amount');
        $this->post('/expenses', $this->expense())->assertRedirect('/expenses')->assertSessionHas('success');
        $this->post('/expenses', $this->expense(['amount' => '1200.50', 'paid_to' => 'K-Electric', 'expense_category_id' => ExpenseCategory::where('name', 'Utilities')->value('id')]));

        $expense = Expense::where('paid_to', 'Landlord')->sole();
        $this->assertSame([$this->isb->id, '50000.00', $this->admin->id], [$expense->branch_id, $expense->amount, $expense->recorded_by]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'expense.recorded', 'subject_id' => $expense->id]);
        $this->get('/expenses')->assertOk()->assertSee('Landlord')->assertSee('K-Electric')->assertSee(currency_format('51200.50'));
        $this->get('/expenses?category='.$this->rent->id)->assertSee('Landlord')->assertDontSee('K-Electric');
        $csv = $this->get('/expenses?export=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('Landlord', $csv);

        // Final: no edits or deletes; void needs a reason and happens once.
        $this->post('/expenses/'.$expense->id.'/void', ['void_reason' => 'no'])->assertSessionHasErrors('void_reason');
        $this->post('/expenses/'.$expense->id.'/void', ['void_reason' => 'Entered twice'])->assertSessionHas('success');
        $this->post('/expenses/'.$expense->id.'/void', ['void_reason' => 'Entered twice'])->assertSessionHasErrors('void_reason');
        $expense->refresh();
        $this->assertSame(['Entered twice', $this->admin->id], [$expense->void_reason, $expense->voided_by]);
        $this->get('/expenses')->assertSee('Voided')->assertSee(currency_format('1200.50'));
        $this->expectException(\LogicException::class);
        $expense->update(['amount' => '1']);
    }

    public function test_expenses_stay_in_their_branch_and_all_branches_is_view_only(): void
    {
        $this->workIn($this->isb);
        $this->post('/expenses', $this->expense());
        $expense = Expense::sole();

        $this->workIn($this->main);
        $this->get('/expenses')->assertOk()->assertDontSee('Landlord');
        $this->post('/expenses/'.$expense->id.'/void', ['void_reason' => 'Not ours here'])->assertNotFound();
        $this->post('/expenses', $this->expense(['paid_to' => 'Main landlord']));
        $this->assertSame($this->main->id, Expense::where('paid_to', 'Main landlord')->value('branch_id'));

        $this->workIn('all');
        $this->get('/expenses')->assertOk()->assertSee('Landlord')->assertSee('Main landlord')->assertSee('ISB');
        $this->get('/expenses/create')->assertRedirect();
        $this->post('/expenses', $this->expense(['paid_to' => 'Nobody']));
        $this->assertSame(0, Expense::where('paid_to', 'Nobody')->count());
        $this->expectException(\LogicException::class);
        $expense->delete();
    }

    public function test_categories_are_managed_and_inactive_ones_are_not_offered(): void
    {
        $this->workIn($this->isb);
        $this->post('/expenses/categories', ['name' => 'Rent'])->assertSessionHasErrors('name');
        $this->post('/expenses/categories', ['name' => 'Cleaning'])->assertRedirect('/expenses/categories');
        $cleaning = ExpenseCategory::where('name', 'Cleaning')->sole();
        $this->put('/expenses/categories/'.$cleaning->id, ['name' => 'Cleaning supplies', 'is_active' => 0])->assertSessionHasNoErrors();
        $this->assertFalse($cleaning->fresh()->is_active);
        $this->get('/expenses/create')->assertDontSee('>Cleaning supplies</option>', false)->assertSee('>Rent</option>', false);
        $this->post('/expenses', $this->expense(['expense_category_id' => $cleaning->id]))->assertSessionHasErrors('expense_category_id');
        $this->get('/expenses/categories')->assertOk()->assertSee('Cleaning supplies');
        $this->assertDatabaseHas('audit_logs', ['action' => 'expense_category.updated', 'subject_id' => $cleaning->id]);
    }

    public function test_profit_and_loss_per_branch_and_dashboard(): void
    {
        $course = Course::create(['name' => 'German A1', 'level' => 'A1', 'total_fee' => 100000, 'teacher_per_student_amount' => 0, 'duration_weeks' => 8]);
        foreach ([$this->main, $this->isb] as $branch) {
            $teacher = User::factory()->create(['role' => 'teacher', 'is_active' => true]);
            $teacher->forceFill(['branch_id' => $branch->id])->save();
            $student = User::factory()->create(['role' => 'student', 'is_active' => true]);
            $student->forceFill(['branch_id' => $branch->id])->save();
            $batch = Batch::forceCreate(['course_id' => $course->id, 'teacher_id' => $teacher->id, 'name' => 'Batch '.$branch->code,
                'start_date' => today(), 'status' => 'ongoing', 'max_students' => 10, 'branch_id' => $branch->id]);
            $enrollment = app(EnrollmentService::class)->enrollStudent($student->id, $batch->id, 0, 1);
            app(PaymentService::class)->pay($enrollment->id, $branch->is($this->isb) ? '30000.00' : '20000.00', 'cash', (string) Str::uuid(), $this->admin);
        }
        $this->workIn($this->isb);
        $this->post('/expenses', $this->expense(['amount' => '12000']));
        $this->post('/expenses', $this->expense(['amount' => '999', 'spent_on' => '2026-11-30']));   // previous month

        $rows = app(ProfitLossService::class)->byBranch(now());
        $this->assertSame(['fees' => 3000000, 'refunds' => 0, 'salaries' => 0, 'expenses' => 1200000, 'net' => 1800000], $rows[$this->isb->id]);
        $this->assertSame(2000000, $rows[$this->main->id]['net']);

        $this->get('/reports/profit-loss')->assertOk()->assertSee('Islamabad')
            ->assertSee(currency_format('18000.00'))->assertDontSee($this->main->name.'</strong>', false);
        $this->workIn('all');
        $this->get('/reports/profit-loss')->assertOk()->assertSee('Islamabad')->assertSee($this->main->name)->assertSee('Total')
            ->assertSee(currency_format('38000.00'));
        $this->get('/reports/profit-loss?month=2026-11')->assertOk()->assertSee(currency_format('999.00'));
        $csv = $this->get('/reports/profit-loss?export=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('Total,50000.00,0.00,0.00,12000.00,38000.00', $csv);
        $this->followingRedirects()->get(route('dashboard'))->assertOk()->assertSee('This month expenses')->assertSee(currency_format('12000.00'));
        $this->get('/reports')->assertOk()->assertSee(route('reports.profit-loss'), false);
    }

    public function test_staff_need_the_expenses_permission_and_never_see_profit_and_loss(): void
    {
        $staff = User::factory()->create(['role' => 'staff', 'is_active' => true]);
        $staff->forceFill(['branch_id' => $this->isb->id])->save();
        $this->actingAs($staff)->get('/expenses')->assertForbidden();

        $this->actingAs($this->admin)->put('/accounts/permissions', ['permissions' => ['staff' => ['expenses' => ['view' => '1', 'create' => '1']]]]);
        $this->actingAs($staff)->get('/expenses')->assertOk()->assertDontSee('Void</summary>', false);
        $this->post('/expenses', $this->expense())->assertRedirect('/expenses');
        $this->assertSame($this->isb->id, Expense::sole()->branch_id);
        $this->post('/expenses/'.Expense::sole()->id.'/void', ['void_reason' => 'Mistake made'])->assertForbidden();
        $this->get('/reports/profit-loss')->assertForbidden();
        $this->get('/expenses/categories')->assertForbidden();
    }
}
