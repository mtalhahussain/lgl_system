<?php

namespace Tests\Feature;

use App\Exceptions\BranchSelectionRequired;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Lead;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\BranchContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BranchContextTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $main;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->main = Branch::sole();
    }

    private function secondBranch(bool $active = true): Branch
    {
        return Branch::create(['name' => 'Islamabad', 'code' => 'ISB', 'is_active' => $active]);
    }

    private function lead(array $extra = []): array
    {
        return ['name' => 'Walk In', 'phone' => '03001230000', 'status' => 'new'] + $extra;
    }

    public function test_single_branch_needs_no_choice_and_records_land_there(): void
    {
        $page = $this->actingAs($this->admin)->followingRedirects()->get(route('dashboard'))->assertOk();
        $page->assertSee('<meta name="branch-context" content="b'.$this->main->id.'">', false)
            ->assertSee($this->main->name)->assertDontSee('All branches')->assertDontSee('read-only for new records');

        $this->post(route('leads.store'), $this->lead())->assertRedirect();
        $this->assertSame($this->main->id, Lead::sole()->branch_id);
    }

    public function test_all_branches_is_view_only_for_new_records(): void
    {
        $this->secondBranch();
        $this->actingAs($this->admin)->followingRedirects()->get(route('dashboard'))->assertOk()
            ->assertSee('<meta name="branch-context" content="all">', false)
            ->assertSee('read-only for new records');

        $this->from(route('leads.index'))->get(route('leads.create'))
            ->assertRedirect(route('leads.index'))->assertSessionHas('error', BranchSelectionRequired::MESSAGE);
        $this->get(route('batches.create'))->assertRedirect()->assertSessionHas('error', BranchSelectionRequired::MESSAGE);
        // Institute-wide pages stay open.
        $this->get(route('branches.create'))->assertOk();
        $this->get(route('courses.create'))->assertOk();

        // Server-side: a direct POST is refused too and nothing is saved.
        $this->from(route('leads.index'))->post(route('leads.store'), $this->lead())
            ->assertRedirect(route('leads.index'))->assertSessionHas('error', BranchSelectionRequired::MESSAGE);
        $this->postJson(route('leads.store'), $this->lead())->assertStatus(409)
            ->assertJson(['message' => BranchSelectionRequired::MESSAGE]);
        $this->post(route('staff.store'), ['name' => 'Guard', 'designation' => 'Guard', 'phone' => '03001112222', 'monthly_salary' => '100'])
            ->assertSessionHas('error', BranchSelectionRequired::MESSAGE);
        $this->assertSame(0, Lead::count());
        $this->assertSame(0, User::where('role', 'staff')->count());

        // Admin accounts are central, so they may still be added.
        $this->post(route('accounts.store'), ['role' => 'admin', 'name' => 'Second Admin', 'email' => 'second@example.test'])
            ->assertSessionDoesntHaveErrors();
        $this->assertNull(User::where('email', 'second@example.test')->sole()->branch_id);
    }

    public function test_admin_switches_branch_per_session_and_it_is_audited(): void
    {
        $isb = $this->secondBranch();
        $this->actingAs($this->admin)->from(route('leads.index'))
            ->post(route('branch-context.switch'), ['branch' => (string) $isb->id])
            ->assertRedirect(route('leads.index'))->assertSessionHas(BranchContext::SESSION_KEY, $isb->id)
            ->assertSessionHas('success', 'Now working in Islamabad (ISB).');

        $this->followingRedirects()->get(route('dashboard'))->assertSee('<meta name="branch-context" content="b'.$isb->id.'">', false)
            ->assertSee('Islamabad (ISB)')->assertDontSee('read-only for new records');
        $this->post(route('leads.store'), $this->lead(['_branch' => 'b'.$isb->id]))->assertRedirect();
        $this->assertSame($isb->id, Lead::sole()->branch_id);

        $log = AuditLog::where('action', 'branch.context_switched')->sole();
        $this->assertSame([$this->admin->id, $isb->id, 'All branches', 'Islamabad (ISB)'],
            [$log->actor_id, $log->subject_id, $log->changes['before'], $log->changes['after']]);

        $this->post(route('branch-context.switch'), ['branch' => 'all'])->assertSessionHas(BranchContext::SESSION_KEY, 'all');
        $this->followingRedirects()->get(route('dashboard'))->assertSee('<meta name="branch-context" content="all">', false);

        // Another admin's session is independent.
        $other = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->flushSession();
        $this->actingAs($other)->followingRedirects()->get(route('dashboard'))->assertSee('<meta name="branch-context" content="all">', false);
    }

    public function test_switching_rejects_inactive_or_unknown_branches_and_forgets_deactivated_choice(): void
    {
        $isb = $this->secondBranch();
        $closed = Branch::create(['name' => 'Closed', 'code' => 'CLS', 'is_active' => false]);
        $this->actingAs($this->admin);
        $this->post(route('branch-context.switch'), ['branch' => (string) $closed->id])->assertSessionHasErrors('branch');
        $this->post(route('branch-context.switch'), ['branch' => '99999'])->assertSessionHasErrors('branch');
        $this->assertSame(0, AuditLog::where('action', 'branch.context_switched')->count());

        $this->post(route('branch-context.switch'), ['branch' => (string) $isb->id]);
        $isb->update(['is_active' => false]);
        $this->followingRedirects()->get(route('dashboard'))->assertOk()
            ->assertSee('The branch you were working in is no longer active.')
            ->assertSee('<meta name="branch-context" content="b'.$this->main->id.'">', false)
            ->assertSessionMissing(BranchContext::SESSION_KEY);
    }

    public function test_stale_form_from_another_branch_is_refused_with_clear_message(): void
    {
        $isb = $this->secondBranch();
        $this->actingAs($this->admin)->post(route('branch-context.switch'), ['branch' => (string) $this->main->id]);
        // Every @csrf form carries the branch it was rendered in.
        $this->get(route('leads.create'))->assertOk()
            ->assertSee('<input type="hidden" name="_branch" value="b'.$this->main->id.'">', false);

        // Another tab switches to Islamabad; the old Main form is submitted.
        $this->post(route('branch-context.switch'), ['branch' => (string) $isb->id]);
        $this->from(route('leads.create'))->post(route('leads.store'), $this->lead(['_branch' => 'b'.$this->main->id]))
            ->assertRedirect(route('leads.create'))
            ->assertSessionHas('error', 'This page was opened for '.$this->main->name.' (MAIN), but you are now working in Islamabad (ISB). Nothing was saved. Reload the page and try again.')
            ->assertSessionHasInput('name', 'Walk In');
        $this->withHeader(BranchContext::HEADER, 'all')->postJson(route('leads.store'), $this->lead())->assertStatus(409);
        $this->assertSame(0, Lead::count());

        // The switcher itself is never blocked by a stale token.
        $this->post(route('branch-context.switch'), ['branch' => 'all', '_branch' => 'b'.$this->main->id])
            ->assertSessionHas(BranchContext::SESSION_KEY, 'all');
    }

    public function test_staff_are_fixed_to_their_branch_and_cannot_switch(): void
    {
        $isb = $this->secondBranch();
        $staff = User::factory()->create(['role' => 'staff', 'is_active' => true]);
        $staff->forceFill(['branch_id' => $isb->id])->save();
        $grants = collect(config('modules.staff'))->map(fn ($module) => array_fill_keys(array_keys($module['actions']), '1'))->all();
        $this->actingAs($this->admin)->put('/accounts/permissions', ['permissions' => ['staff' => $grants]]);
        RolePermission::flushCache();

        $this->actingAs($staff)->get(route('leads.index'))->assertOk()
            ->assertSee('<meta name="branch-context" content="b'.$isb->id.'">', false)
            ->assertSee('Islamabad (ISB)')->assertDontSee('Work in branch');
        $this->post(route('branch-context.switch'), ['branch' => (string) $this->main->id])->assertForbidden();
        $this->post(route('leads.store'), $this->lead(['_branch' => 'b'.$isb->id]))->assertRedirect();
        $this->assertSame($isb->id, Lead::sole()->branch_id);
    }

    public function test_teachers_and_students_keep_their_portals_without_a_switcher(): void
    {
        $this->secondBranch();
        foreach (['teacher', 'student'] as $role) {
            $user = User::factory()->create(['role' => $role, 'is_active' => true]);
            $this->actingAs($user)->post(route('branch-context.switch'), ['branch' => 'all'])->assertForbidden();
            $this->followingRedirects()->get(route('dashboard'))->assertOk()->assertDontSee('name="branch-context"', false)->assertDontSee('Work in branch');
        }
    }

    public function test_records_outside_web_requests_never_use_a_previous_session_context(): void
    {
        $this->secondBranch();
        // An All-branches request must not leak into later non-request work (CLI, jobs, webhooks).
        $this->actingAs($this->admin)->followingRedirects()->get(route('dashboard'))->assertOk();
        $this->assertFalse(app(BranchContext::class)->isResolved());
        $lead = Lead::create(['name' => 'Web form', 'phone' => '03001234567', 'status' => 'new', 'source' => Lead::SOURCE_MANUAL]);
        $this->assertSame($this->main->id, $lead->branch_id);
    }
}
