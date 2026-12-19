<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RequiredPasswordChangeTest extends TestCase
{
    use RefreshDatabase;

    private function pendingUser(string $role = 'student'): User
    {
        return User::factory()->create([
            'role' => $role, 'is_active' => true, 'password' => 'temporary-password',
            'must_change_password' => true, 'remember_token' => 'old-remember-token',
        ]);
    }

    public function test_login_requires_change_before_any_intended_destination_and_logout_remains_available(): void
    {
        foreach (['teacher', 'student'] as $role) {
            $user = $this->pendingUser($role);
            $this->withSession(['url.intended' => url('/'.$role.'/dashboard')])
                ->post('/login', ['email' => $user->email, 'password' => 'temporary-password', 'remember' => 1])
                ->assertRedirect(route('password.required'));
            $this->assertAuthenticatedAs($user);
            $this->get('/dashboard')->assertRedirect(route('password.required'));
            $this->get('/'.$role.'/dashboard')->assertRedirect(route('password.required'));
            $this->get('/profile')->assertRedirect(route('password.required'));
            $this->put('/profile', ['name' => 'Bypass', 'must_change_password' => false])->assertRedirect(route('password.required'));
            $this->getJson('/notifications/feed')->assertForbidden()->assertJsonPath('redirect', route('password.required'));
            $this->assertNotSame('Bypass', $user->fresh()->name);
            $this->assertTrue($user->fresh()->must_change_password);
            $this->get(route('password.required'))->assertOk()->assertSee('Choose your own password')
                ->assertSee('role="dialog"', false)->assertDontSee('name="must_change_password"', false);
            $this->post('/logout')->assertRedirect('/');
            $this->assertGuest();
        }
    }

    public function test_required_change_rejects_wrong_current_same_short_and_unconfirmed_passwords(): void
    {
        $user = $this->pendingUser();
        $this->actingAs($user);
        $valid = ['current_password' => 'temporary-password', 'password' => 'my-new-password', 'password_confirmation' => 'my-new-password'];
        foreach ([
            ['data' => ['current_password' => 'wrong-password'], 'error' => 'current_password'],
            ['data' => ['password' => 'temporary-password', 'password_confirmation' => 'temporary-password'], 'error' => 'password'],
            ['data' => ['password' => 'short', 'password_confirmation' => 'short'], 'error' => 'password'],
            ['data' => ['password_confirmation' => 'mismatch'], 'error' => 'password'],
        ] as $case) {
            $this->putJson(route('password.required.update'), array_replace($valid, $case['data']))
                ->assertUnprocessable()->assertJsonValidationErrors($case['error']);
            $this->assertTrue($user->fresh()->must_change_password);
            $this->assertTrue(Hash::check('temporary-password', $user->fresh()->password));
        }
        $this->assertSame(0, AuditLog::where('action', 'user.password_changed')->count());
        $this->get('/student/dashboard')->assertRedirect(route('password.required'));
    }

    public function test_successful_change_unblocks_both_roles_and_old_password_stops_working(): void
    {
        foreach (['teacher', 'student'] as $role) {
            $user = $this->pendingUser($role);
            $this->actingAs($user)->withSession(['url.intended' => url('/admin/dashboard')])
                ->put(route('password.required.update'), [
                    'current_password' => 'temporary-password', 'password' => 'my-new-password',
                    'password_confirmation' => 'my-new-password', 'role' => 'admin', 'is_active' => false,
                ])->assertRedirect(route('dashboard'))->assertSessionMissing('url.intended');
            $user->refresh();
            $this->assertFalse($user->must_change_password);
            $this->assertTrue(Hash::check('my-new-password', $user->password));
            $this->assertNotSame('old-remember-token', $user->remember_token);
            $this->assertSame($role, $user->role);
            $this->assertTrue($user->is_active);
            $audit = AuditLog::where('action', 'user.password_changed')->where('subject_id', $user->id)->sole();
            $this->assertSame(['required_change_completed' => true], $audit->changes);
            $this->get('/'.$role.'/dashboard')->assertOk();
            $this->get(route('password.required'))->assertRedirect(route('dashboard'));
            $this->post('/logout');
            $this->post('/login', ['email' => $user->email, 'password' => 'temporary-password'])->assertSessionHasErrors('email');
            $this->post('/login', ['email' => $user->email, 'password' => 'my-new-password'])->assertRedirect('/'.$role.'/dashboard');
            $this->post('/logout');
        }
    }

    public function test_guest_inactive_and_already_completed_accounts_cannot_use_the_change_endpoint(): void
    {
        $this->get(route('password.required'))->assertRedirect(route('login'));
        $this->put(route('password.required.update'), [])->assertRedirect(route('login'));
        $user = $this->pendingUser();
        $user->update(['is_active' => false]);
        $this->actingAs($user)->get(route('password.required'))->assertRedirect(route('login'));
        $this->assertGuest();

        $user->update(['is_active' => true, 'must_change_password' => false]);
        $hash = $user->password;
        $this->actingAs($user)->put(route('password.required.update'), [
            'current_password' => 'temporary-password', 'password' => 'should-not-save', 'password_confirmation' => 'should-not-save',
        ])->assertRedirect(route('dashboard'));
        $this->assertSame($hash, $user->fresh()->password);
    }

    public function test_required_password_attempts_are_throttled_without_clearing_the_requirement(): void
    {
        $user = $this->pendingUser();
        $this->actingAs($user);
        $data = ['current_password' => 'incorrect-password', 'password' => 'my-new-password', 'password_confirmation' => 'my-new-password'];
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->putJson(route('password.required.update'), $data)->assertUnprocessable();
        }
        $this->putJson(route('password.required.update'), array_replace($data, ['current_password' => 'temporary-password']))
            ->assertStatus(429);
        $this->assertTrue($user->fresh()->must_change_password);
        $this->assertTrue(Hash::check('temporary-password', $user->fresh()->password));
    }

    public function test_gate_reads_database_state_on_every_request_and_module_switch_cannot_block_change(): void
    {
        $user = $this->pendingUser('teacher');
        $user->update(['must_change_password' => false]);
        $this->actingAs($user);
        User::whereKey($user->id)->update(['must_change_password' => true]);
        RolePermission::create(['role' => 'teacher', 'module' => 'students', 'action' => 'view', 'allowed' => false]);
        $this->get('/students')->assertRedirect(route('password.required'));
        $this->get(route('password.required'))->assertOk();
        $this->putJson('/profile', ['name' => 'Bypass'])->assertForbidden();
    }

    public function test_admin_and_staff_are_not_subject_to_the_teacher_student_gate(): void
    {
        foreach (['admin', 'staff'] as $role) {
            $user = $this->pendingUser($role);
            $this->actingAs($user)->get('/dashboard')->assertRedirect('/'.$role.'/dashboard');
            $this->get(route('password.required'))->assertRedirect(route('dashboard'));
        }
    }

    public function test_users_create_marks_only_teacher_student_passwords_as_temporary(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($admin);
        foreach (['teacher', 'student', 'admin', 'staff'] as $role) {
            $this->post('/accounts', [
                'role' => $role, 'name' => 'New '.$role, 'email' => $role.'@example.test', 'phone' => '03001234567',
                'password' => 'temporary-password', 'password_confirmation' => 'temporary-password',
                'salary_type' => 'monthly', 'monthly_salary' => '10000', 'designation' => 'Receptionist',
                'must_change_password' => false,
            ])->assertSessionHasNoErrors()->assertRedirect();
            $user = User::where('email', $role.'@example.test')->sole();
            $this->assertSame(in_array($role, ['teacher', 'student'], true), $user->must_change_password);
        }
    }
}
