<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Branch;
use App\Models\ClassSession;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Lead;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\EnrollmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BranchScopingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $main;

    private Branch $isb;

    private array $people = [];

    private array $batches = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->main = Branch::sole();
        $this->isb = Branch::create(['name' => 'Islamabad', 'code' => 'ISB']);
        foreach (['main' => $this->main, 'isb' => $this->isb] as $key => $branch) {
            foreach (['teacher', 'student'] as $role) {
                $user = User::factory()->create(['role' => $role, 'is_active' => true, 'name' => ucfirst($role).' '.strtoupper($key)]);
                $user->forceFill(['branch_id' => $branch->id])->save();
                $this->people[$key][$role] = $user;
            }
            $this->batches[$key] = $this->batch($this->people[$key]['teacher'], $branch, 'Batch '.strtoupper($key));
            $lead = new Lead(['name' => 'Lead '.strtoupper($key), 'phone' => '0300'.random_int(1000000, 9999999), 'status' => 'new']);
            $lead->branch_id = $branch->id;
            $lead->save();
        }
    }

    private function course(): Course
    {
        return Course::firstOrCreate(['name' => 'German A1', 'level' => 'A1'], ['total_fee' => '100.00',
            'teacher_per_student_amount' => 0, 'duration_weeks' => 12, 'is_active' => true]);
    }

    private function batch(User $teacher, Branch $branch, string $name): Batch
    {
        return Batch::forceCreate(['course_id' => $this->course()->id, 'teacher_id' => $teacher->id, 'name' => $name,
            'start_date' => today(), 'status' => 'ongoing', 'max_students' => 10, 'branch_id' => $branch->id]);
    }

    private function workIn(Branch|string $branch): void
    {
        $this->actingAs($this->admin)->post(route('branch-context.switch'), ['branch' => $branch instanceof Branch ? (string) $branch->id : $branch]);
    }

    public function test_admin_lists_show_only_the_working_branch_and_all_branches_shows_both(): void
    {
        $this->workIn($this->main);
        $this->get(route('students.index'))->assertOk()->assertSee('Student MAIN')->assertDontSee('Student ISB');
        $this->get(route('teachers.index'))->assertOk()->assertSee('Teacher MAIN')->assertDontSee('Teacher ISB');
        $this->get(route('batches.index'))->assertOk()->assertSee('Batch MAIN')->assertDontSee('Batch ISB');
        $this->get(route('leads.index'))->assertOk()->assertSee('Lead MAIN')->assertDontSee('Lead ISB');

        $this->workIn('all');
        $this->get(route('students.index'))->assertOk()->assertSee('Student MAIN')->assertSee('Student ISB');
        $this->get(route('batches.index'))->assertOk()->assertSee('Batch MAIN')->assertSee('Batch ISB');
    }

    public function test_records_of_another_branch_cannot_be_opened_or_changed_by_id(): void
    {
        $this->workIn($this->main);
        $isbStudent = $this->people['isb']['student'];
        $isbBatch = $this->batches['isb'];
        $isbLead = Lead::withoutGlobalScopes()->where('name', 'Lead ISB')->sole();

        $this->get(route('students.show', $isbStudent))->assertNotFound();
        $this->get(route('students.edit', $isbStudent))->assertNotFound();
        $this->get(route('teachers.show', $this->people['isb']['teacher']))->assertNotFound();
        $this->get(route('batches.show', $isbBatch))->assertNotFound();
        $this->get(route('batches.edit', $isbBatch))->assertNotFound();
        $this->put(route('batches.update', $isbBatch), ['name' => 'Hijacked'])->assertNotFound();
        $this->get(route('leads.show', $isbLead))->assertNotFound();
        $this->delete(route('leads.destroy', $isbLead))->assertNotFound();
        $this->assertSame('Batch ISB', $isbBatch->fresh()->name);
        $this->assertNotNull($isbLead->fresh());

        // Own branch still works.
        $this->get(route('students.show', $this->people['main']['student']))->assertOk();
        $this->get(route('batches.show', $this->batches['main']))->assertOk();
    }

    public function test_dropdowns_offer_only_people_of_the_working_branch(): void
    {
        $this->workIn($this->isb);
        $this->get(route('batches.create'))->assertOk()->assertSee('Teacher ISB')->assertDontSee('Teacher MAIN');
    }

    public function test_staff_see_only_their_own_branch(): void
    {
        $staff = User::factory()->create(['role' => 'staff', 'is_active' => true]);
        $staff->forceFill(['branch_id' => $this->isb->id])->save();
        $grants = collect(config('modules.staff'))->map(fn ($module) => array_fill_keys(array_keys($module['actions']), '1'))->all();
        $this->actingAs($this->admin)->put('/accounts/permissions', ['permissions' => ['staff' => $grants]]);
        RolePermission::flushCache();

        $this->actingAs($staff)->get(route('students.index'))->assertOk()->assertSee('Student ISB')->assertDontSee('Student MAIN');
        $this->get(route('students.show', $this->people['main']['student']))->assertNotFound();
        $this->get(route('leads.index'))->assertOk()->assertSee('Lead ISB')->assertDontSee('Lead MAIN');
    }

    public function test_teacher_in_two_branches_keeps_all_assigned_batches(): void
    {
        $teacher = $this->people['main']['teacher'];
        $teacher->branches()->syncWithoutDetaching([$this->isb->id]);
        $this->batch($teacher, $this->isb, 'Evening ISB');

        $this->actingAs($teacher)->get(route('batches.index'))->assertOk()
            ->assertSee('Batch MAIN')->assertSee('Evening ISB')->assertDontSee('Batch ISB');

        // Admin working in Islamabad sees this teacher there too (assigned), but not the Main-only one.
        $this->workIn($this->isb);
        $this->get(route('teachers.index'))->assertOk()->assertSee('Teacher MAIN')->assertSee('Teacher ISB');
    }

    public function test_students_cannot_join_a_batch_of_another_branch(): void
    {
        try {
            app(EnrollmentService::class)->enrollStudent($this->people['isb']['student']->id, $this->batches['main']->id, 0, 1);
            $this->fail('Cross-branch admission was allowed.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('another branch', $e->errors()['batch_id'][0]);
        }
        $this->assertSame(0, Enrollment::withoutGlobalScopes()->count());

        $enrollment = app(EnrollmentService::class)->enrollStudent($this->people['main']['student']->id, $this->batches['main']->id, 0, 1);
        $this->expectException(ValidationException::class);
        $enrollment->update(['batch_id' => $this->batches['isb']->id]);
    }

    public function test_batches_need_a_teacher_of_their_branch_and_admin_assigns_teaching_branches(): void
    {
        $teacher = $this->people['main']['teacher'];
        try {
            $this->batch($teacher, $this->isb, 'Not allowed');
            $this->fail('Teacher from another branch was assigned.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('teacher_id', $e->errors());
        }

        $this->workIn($this->main);
        $this->get(route('teachers.edit', $teacher))->assertOk()->assertSee('Also teaches in')->assertSee('Islamabad');
        $payload = ['name' => $teacher->name, 'email' => $teacher->email, 'phone' => '03001234567', 'address' => 'Street 1',
            'salary_type' => 'monthly', 'teaching_branches_shown' => '1', 'teaching_branches' => [(string) $this->isb->id]];
        $this->put(route('teachers.update', $teacher), $payload)->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing([$this->main->id, $this->isb->id], $teacher->branches()->pluck('branches.id')->all());
        $evening = $this->batch($teacher, $this->isb, 'Evening ISB');
        $this->assertSame($this->isb->id, $evening->branch_id);

        // Removing the branch while a batch there is ongoing is refused.
        $this->put(route('teachers.update', $teacher), ['teaching_branches' => []] + $payload)->assertSessionHasErrors('teaching_branches');
        $this->assertTrue($teacher->teachesInBranch($this->isb->id));
    }

    public function test_child_records_follow_their_batch(): void
    {
        $session = ClassSession::forceCreate(['batch_id' => $this->batches['isb']->id, 'session_date' => today(),
            'start_time' => '10:00', 'end_time' => '11:00', 'status' => 'scheduled', 'topic' => 'Intro']);
        $this->workIn($this->main);
        $this->get(route('class-sessions.show', $session))->assertNotFound();
        $this->workIn($this->isb);
        $this->get(route('class-sessions.show', $session))->assertOk();
    }

    public function test_public_inquiry_asks_for_a_branch_when_there_are_several(): void
    {
        $this->get(route('apply.form'))->assertOk()->assertSee('Select a branch')->assertSee('Islamabad');
        $form = ['name' => 'Visitor', 'phone' => '03009998877', 'program_interest' => 'A1'];
        $this->post(route('apply.store'), $form)->assertSessionHasErrors('branch_id');
        $this->post(route('apply.store'), $form + ['branch_id' => $this->isb->id])->assertRedirect(route('apply.thanks'));
        $this->assertSame($this->isb->id, Lead::withoutGlobalScopes()->where('name', 'Visitor')->sole()->branch_id);

        $this->isb->update(['is_active' => false]);
        $this->get(route('apply.form'))->assertOk()->assertDontSee('Select a branch');
        $this->post(route('apply.store'), ['name' => 'Single', 'phone' => '03001112233', 'program_interest' => 'A1'])->assertRedirect(route('apply.thanks'));
        $this->assertSame($this->main->id, Lead::withoutGlobalScopes()->where('name', 'Single')->sole()->branch_id);
    }

    public function test_admin_pages_render_in_a_specific_branch_and_in_all_branches(): void
    {
        foreach (['main', 'isb'] as $key) {
            app(EnrollmentService::class)->enrollStudent($this->people[$key]['student']->id, $this->batches[$key]->id, 0, 2);
        }
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => in_array('GET', $route->methods(), true) && $route->getName()
                && ! str_contains($route->uri(), '{') && str_contains(implode(',', $route->gatherMiddleware()), 'role:admin')
                && ! str_starts_with($route->getName(), 'whatsapp.') && ! str_starts_with($route->getName(), 'biometric.'))
            ->map(fn ($route) => $route->getName())->values();
        $this->assertGreaterThan(20, $routes->count());
        foreach ([$this->main, 'all'] as $context) {
            $this->workIn($context);
            foreach ($routes as $name) {
                $status = $this->get(route($name))->getStatusCode();
                $this->assertLessThan(500, $status, "{$name} failed in ".($context instanceof Branch ? $context->code : 'all'));
            }
        }
    }
}
