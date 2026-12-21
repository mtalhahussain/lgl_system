<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Contact;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** U181: contacts phone book (shared and private entries, Staff permission). */
class ContactTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $otherAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'name' => 'Owner Admin']);
        $this->otherAdmin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'name' => 'Second Admin']);
    }

    private function contact(array $values = []): array
    {
        return $values + ['name' => 'Aslam AC Repair', 'phone' => '0300 123-4567', 'group' => 'Repair & maintenance', 'company' => 'AC technician'];
    }

    public function test_admin_saves_searches_edits_and_deletes_contacts(): void
    {
        $this->actingAs($this->admin)->get('/contacts/create')->assertOk()->assertSee('Family &amp; relatives', false);
        $this->post('/contacts', $this->contact(['phone' => '03ab']))->assertSessionHasErrors('phone');
        $this->post('/contacts', $this->contact())->assertRedirect('/contacts')->assertSessionHas('success');
        $this->post('/contacts', $this->contact(['name' => 'Cousin Bilal', 'phone' => '+92 321 7654321', 'group' => 'Family & relatives', 'company' => null]));

        $ac = Contact::where('name', 'Aslam AC Repair')->sole();
        $this->assertSame(['03001234567', false, $this->admin->id], [$ac->phone, $ac->is_private, $ac->created_by]);
        $this->get('/contacts')->assertOk()->assertSee('Aslam AC Repair')->assertSee('Cousin Bilal')
            ->assertSee('href="tel:03001234567"', false)->assertSee('https://wa.me/923001234567', false);
        $this->get('/contacts?search=7654321')->assertSee('Cousin Bilal')->assertDontSee('Aslam AC Repair');
        $this->get('/contacts?group='.urlencode('Repair & maintenance'))->assertSee('Aslam AC Repair')->assertDontSee('Cousin Bilal');
        $this->assertStringContainsString('Cousin Bilal', $this->get('/contacts?export=csv')->streamedContent());

        $this->put('/contacts/'.$ac->id, $this->contact(['name' => 'Aslam AC', 'alt_phone' => '021 3456 7890']))->assertRedirect('/contacts');
        $this->assertSame(['Aslam AC', '02134567890'], [$ac->fresh()->name, $ac->fresh()->alt_phone]);
        $this->delete('/contacts/'.$ac->id)->assertRedirect('/contacts');
        $this->assertModelMissing($ac);
        $this->assertDatabaseHas('audit_logs', ['action' => 'contact.deleted', 'subject_id' => $ac->id]);
    }

    public function test_private_contacts_are_visible_only_to_their_creator(): void
    {
        $this->actingAs($this->admin)->post('/contacts', $this->contact(['name' => 'My Sister', 'is_private' => 1]));
        $this->post('/contacts', $this->contact(['name' => 'Shared Plumber']));
        $private = Contact::where('name', 'My Sister')->sole();
        $shared = Contact::where('name', 'Shared Plumber')->sole();
        $this->assertTrue($private->is_private);
        $this->assertSame(['private' => true], AuditLog::where(['action' => 'contact.created', 'subject_id' => $private->id])->sole()->changes);

        $this->actingAs($this->otherAdmin)->get('/contacts')->assertOk()->assertSee('Shared Plumber')->assertDontSee('My Sister');
        $this->get('/contacts?search=Sister')->assertDontSee('My Sister');
        $this->assertStringNotContainsString('My Sister', $this->get('/contacts?export=csv')->streamedContent());
        $this->get('/contacts/'.$private->id.'/edit')->assertNotFound();
        $this->put('/contacts/'.$private->id, $this->contact(['name' => 'Hijacked']))->assertNotFound();
        $this->delete('/contacts/'.$private->id)->assertNotFound();

        // Only the creator can make a shared contact private.
        $this->get('/contacts/'.$shared->id.'/edit')->assertOk()->assertDontSee('name="is_private"', false);
        $this->put('/contacts/'.$shared->id, $this->contact(['name' => 'Shared Plumber', 'is_private' => 1]))->assertRedirect('/contacts');
        $this->assertFalse($shared->fresh()->is_private);
        $this->actingAs($this->admin)->get('/contacts')->assertSee('My Sister');
    }

    public function test_contacts_work_in_all_branches_and_staff_need_permission(): void
    {
        Branch::create(['name' => 'Islamabad', 'code' => 'ISB']);
        $this->actingAs($this->admin)->post(route('branch-context.switch'), ['branch' => 'all']);
        $this->get('/contacts/create')->assertOk();
        $this->post('/contacts', $this->contact())->assertRedirect('/contacts');
        $this->assertSame(1, Contact::count());

        $staff = User::factory()->create(['role' => 'staff', 'is_active' => true]);
        $staff->forceFill(['branch_id' => Branch::where('code', 'ISB')->value('id')])->save();
        $this->actingAs($staff)->get('/contacts')->assertForbidden();
        $this->actingAs($this->admin)->put('/accounts/permissions', ['permissions' => ['staff' => ['contacts' => ['view' => '1', 'create' => '1']]]]);
        $this->actingAs($staff)->get('/contacts')->assertOk()->assertSee('Aslam AC Repair')->assertDontSee('>Delete</button>', false);
        $this->post('/contacts', $this->contact(['name' => 'Desk private', 'is_private' => 1]))->assertRedirect('/contacts');
        $this->delete('/contacts/'.Contact::first()->id)->assertForbidden();
        $this->actingAs($this->admin)->get('/contacts')->assertDontSee('Desk private');
    }
}
