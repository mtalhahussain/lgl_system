<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Lead;
use App\Models\Payment;
use App\Models\RolePermission;
use App\Models\TeacherDue;
use App\Models\User;
use App\Services\EnrollmentService;
use App\Services\PaymentService;
use App\Support\BranchBackfill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class BranchFoundationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
    }

    private function course(): Course
    {
        return Course::firstOrCreate(['name' => 'German A1', 'level' => 'A1'], ['total_fee' => '100.00',
            'teacher_per_student_amount' => 0, 'duration_weeks' => 12]);
    }

    private function batch(User $teacher, ?Branch $branch = null): Batch
    {
        // branch_id is not mass assignable; it is set explicitly from the trusted context.
        return Batch::forceCreate(['course_id' => $this->course()->id, 'teacher_id' => $teacher->id, 'name' => 'Morning '.Str::random(4),
            'start_date' => today(), 'status' => 'ongoing', 'max_students' => 10, 'branch_id' => $branch?->id]);
    }

    public function test_migration_creates_one_default_branch_and_admin_stays_central(): void
    {
        $main = Branch::sole();
        $this->assertSame(['NIPA', 'NIPA', true], [$main->name, $main->code, $main->is_active]);
        $this->assertStringContainsString('Gulshan-e-Iqbal', $main->address);
        $this->assertSame($main->id, Branch::defaultId());
        $this->assertNull($this->admin->fresh()->branch_id);
        $student = User::factory()->create(['role' => 'student']);
        $staff = User::factory()->create(['role' => 'staff']);
        $this->assertSame([$main->id, $main->id], [$student->fresh()->branch_id, $staff->fresh()->branch_id]);
    }

    public function test_backfill_maps_only_unowned_rows_and_is_repeatable(): void
    {
        $main = Branch::sole();
        $other = Branch::create(['name' => 'Second', 'code' => 'SEC']);
        $teacher = User::factory()->create(['role' => 'teacher']);
        $teacher->branches()->attach($other); // teaches in both branches
        $kept = $this->batch($teacher, $other);
        $legacy = $this->batch($teacher);
        $lead = Lead::create(['name' => 'Walk-in', 'phone' => '03001234567', 'status' => 'new']);
        // Simulate rows that existed before branches.
        DB::table('batches')->where('id', $legacy->id)->update(['branch_id' => null]);
        DB::table('leads')->update(['branch_id' => null]);
        DB::table('users')->where('id', $teacher->id)->update(['branch_id' => null]);
        DB::table('branch_user')->delete();

        $counts = BranchBackfill::run();
        $this->assertSame(1, $counts['batches']);
        $this->assertSame(1, $counts['leads']);
        $this->assertSame(1, $counts['branch_user']);
        $this->assertSame($main->id, $legacy->fresh()->branch_id);
        $this->assertSame($other->id, $kept->fresh()->branch_id, 'existing ownership is not overwritten');
        $this->assertSame($main->id, $lead->fresh()->branch_id);
        $this->assertNull($this->admin->fresh()->branch_id);
        $this->assertTrue($teacher->fresh()->load('branches')->branches->contains($main));

        $again = BranchBackfill::run();
        $this->assertSame(0, array_sum($again), 'second run changes nothing');
        $this->assertSame(2, Batch::count());
    }

    public function test_new_records_inherit_branch_from_trusted_links(): void
    {
        $other = Branch::create(['name' => 'Second', 'code' => 'SEC']);
        $teacher = User::factory()->create(['role' => 'teacher', 'branch_id' => $other->id]);
        $student = User::factory()->create(['role' => 'student', 'branch_id' => $other->id]);
        $batch = $this->batch($teacher, $other);
        $enrollment = app(EnrollmentService::class)->enrollStudent($student->id, $batch->id, 0, 1);
        $this->assertSame($other->id, $enrollment->fresh()->branch_id);
        $this->actingAs($this->admin);
        $payment = app(PaymentService::class)->pay($enrollment->id, '10.00', 'cash', (string) Str::uuid(), $this->admin);
        $this->assertSame($other->id, Payment::find($payment->id)->branch_id);

        $salary = TeacherDue::create(['teacher_id' => $teacher->id, 'kind' => 'salary', 'period' => '2026-12',
            'rate' => 1000, 'amount' => 1000, 'created_by' => $this->admin->id]);
        $this->assertSame($other->id, $salary->branch_id, 'salary follows the teacher home branch');
    }

    public function test_branch_id_is_not_mass_assignable(): void
    {
        $other = Branch::create(['name' => 'Second', 'code' => 'SEC']);
        $batch = Batch::create(['course_id' => $this->course()->id, 'teacher_id' => User::factory()->create(['role' => 'teacher'])->id,
            'name' => 'Forged', 'start_date' => today(), 'status' => 'ongoing', 'max_students' => 10, 'branch_id' => $other->id]);
        $this->assertSame(Branch::defaultId(), $batch->fresh()->branch_id);
    }

    public function test_branch_ownership_cannot_be_moved_by_later_edits(): void
    {
        $other = Branch::create(['name' => 'Second', 'code' => 'SEC']);
        $teacher = User::factory()->create(['role' => 'teacher']);
        $student = User::factory()->create(['role' => 'student']);
        $enrollment = app(EnrollmentService::class)->enrollStudent($student->id, $this->batch($teacher)->id, 0, 1);
        $this->expectException(\LogicException::class);
        Enrollment::find($enrollment->id)->forceFill(['branch_id' => $other->id])->save();
    }

    public function test_admin_manages_branches_with_audit(): void
    {
        $this->actingAs($this->admin)->get(route('branches.index'))->assertOk()->assertSee('NIPA');
        $this->get(route('branches.create'))->assertOk();
        $this->post(route('branches.store'), ['name' => 'Islamabad', 'code' => 'isb', 'phone' => '+92 51 1234567'])
            ->assertRedirect(route('branches.index'));
        $branch = Branch::where('code', 'ISB')->sole();
        $this->post(route('branches.store'), ['name' => 'Islamabad', 'code' => 'ISB'])->assertSessionHasErrors(['name', 'code']);
        $this->post(route('branches.store'), ['name' => 'Bad', 'code' => 'I-1'])->assertSessionHasErrors('code');
        $this->put(route('branches.update', $branch), ['name' => 'Islamabad Blue Area', 'code' => 'ISB'])->assertSessionHasNoErrors();
        $this->assertSame('Islamabad Blue Area', $branch->fresh()->name);
        $this->get(route('branches.index'))->assertSee('Islamabad Blue Area');
        $this->assertSame(['branch.created', 'branch.updated'],
            AuditLog::where('subject_type', 'branch')->orderBy('id')->pluck('action')->all());
    }

    public function test_deactivation_keeps_records_and_one_branch_stays_active(): void
    {
        $main = Branch::sole();
        $this->actingAs($this->admin)->patch(route('branches.toggle', $main))->assertSessionHasErrors('branch');
        $this->assertTrue($main->fresh()->is_active);
        $second = Branch::create(['name' => 'Second', 'code' => 'SEC']);
        $this->patch(route('branches.toggle', $main))->assertSessionHasNoErrors();
        $this->assertFalse($main->fresh()->is_active);
        $this->patch(route('branches.toggle', $second))->assertSessionHasErrors('branch');
        $this->patch(route('branches.toggle', $main))->assertSessionHasNoErrors();
        $this->assertTrue($main->fresh()->is_active);
    }

    public function test_branch_with_history_cannot_be_deleted(): void
    {
        $main = Branch::sole();
        User::factory()->create(['role' => 'student']);
        $empty = Branch::create(['name' => 'Empty', 'code' => 'EMP']);
        $this->actingAs($this->admin)->delete(route('branches.destroy', $main))->assertSessionHasErrors('branch');
        $this->assertNotNull($main->fresh());
        $this->delete(route('branches.destroy', $empty))->assertRedirect(route('branches.index'));
        $this->assertNull($empty->fresh());
    }

    public function test_branch_management_is_admin_only_even_for_fully_granted_staff(): void
    {
        $staff = User::factory()->create(['role' => 'staff', 'is_active' => true, 'email' => 'desk@example.test',
            'designation' => 'Receptionist', 'salary_type' => 'monthly']);
        $grants = collect(config('modules.staff'))->map(fn ($module) => array_fill_keys(array_keys($module['actions']), '1'))->all();
        $this->actingAs($this->admin)->put('/accounts/permissions', ['permissions' => ['staff' => $grants]]);
        RolePermission::flushCache();
        $main = Branch::sole();
        foreach ([$staff, User::factory()->create(['role' => 'teacher']), User::factory()->create(['role' => 'student'])] as $user) {
            $this->actingAs($user)->get(route('branches.index'))->assertForbidden();
            $this->post(route('branches.store'), ['name' => 'X', 'code' => 'XX'])->assertForbidden();
            $this->patch(route('branches.toggle', $main))->assertForbidden();
        }
        $this->assertSame(1, Branch::count());
    }

    public function test_branch_seeder_turns_an_automatic_main_branch_into_nipa_and_respects_admin_edits(): void
    {
        $first = Branch::sole();
        DB::table('branches')->where('id', $first->id)->update(['name' => 'Old — Main', 'code' => 'MAIN', 'address' => null]);
        $lead = Lead::create(['name' => 'Walk-in', 'phone' => '03001234567', 'status' => 'new']);
        DB::table('leads')->update(['branch_id' => null]);

        $this->seed(\Database\Seeders\BranchSeeder::class);
        $first->refresh();
        $this->assertSame(['NIPA', 'NIPA', '+923240229441'], [$first->name, $first->code, $first->phone]);
        $this->assertSame($first->id, $lead->fresh()->branch_id, 'unowned rows are mapped, nothing duplicated');
        $this->assertSame(1, Branch::count());

        // Once Admin renames it, the seeder leaves it alone.
        $first->update(['name' => 'Karachi NIPA', 'code' => 'KHI']);
        $this->seed(\Database\Seeders\BranchSeeder::class);
        $this->assertSame(['Karachi NIPA', 'KHI'], [$first->fresh()->name, $first->fresh()->code]);
        $this->assertSame(1, Branch::count());
    }
}
