<?php

namespace Tests\Feature;

use App\Biometric\MachineUserSync;
use App\Models\Batch;
use App\Models\BatchExam;
use App\Models\BiometricDevice;
use App\Models\BiometricDeviceUser;
use App\Models\Branch;
use App\Models\BranchSetting;
use App\Models\Course;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** U179: per-branch operational settings and the "Sync all users" / teacher sync buttons. No machine is contacted. */
class BranchSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $main;

    private Branch $isb;

    protected function setUp(): void
    {
        parent::setUp();
        MachineUserSync::forgetReady();
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->main = Branch::sole();
        $this->isb = Branch::create(['name' => 'Islamabad', 'code' => 'ISB']);
    }

    private function workIn(Branch|string $branch): void
    {
        $this->actingAs($this->admin)->post(route('branch-context.switch'), ['branch' => $branch instanceof Branch ? (string) $branch->id : $branch]);
    }

    private function person(string $role, Branch $branch): User
    {
        $user = User::factory()->create(['role' => $role, 'is_active' => true, 'name' => ucfirst($role).' '.$branch->code]);
        $user->forceFill(['branch_id' => $branch->id])->save();

        return $user;
    }

    private function device(Branch $branch): BiometricDevice
    {
        $device = new BiometricDevice(['name' => 'Gate '.$branch->code, 'timezone' => 'Asia/Karachi', 'is_active' => true]);
        $device->branch_id = $branch->id;
        $device->save();

        return $device;
    }

    public function test_each_branch_overrides_slot_days_and_pass_percent(): void
    {
        $this->workIn($this->isb);
        $this->get('/settings')->assertOk()->assertSee('Settings for Islamabad')->assertSee('Default (7 days)');
        $this->put('/settings/branch', ['branch_teacher_free_slot_days' => 25])->assertSessionHasErrors('branch_teacher_free_slot_days');
        $this->put('/settings/branch', ['branch_teacher_free_slot_days' => 3, 'branch_exam_pass_percent' => '60.50'])
            ->assertSessionHasNoErrors()->assertRedirect('/settings');
        $this->assertSame(['exam_pass_percent' => '60.5', 'teacher_free_slot_days' => '3'],
            BranchSetting::where('branch_id', $this->isb->id)->orderBy('key')->pluck('value', 'key')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'branch.settings_updated', 'subject_id' => $this->isb->id]);

        $this->assertSame([3, 7, 7], [Setting::teacherFreeSlotDays($this->isb->id), Setting::teacherFreeSlotDays($this->main->id), Setting::teacherFreeSlotDays()]);
        $this->assertSame([60.5, (float) BatchExam::DEFAULT_PASS_PERCENT], [BatchExam::passPercentFor($this->isb->id), BatchExam::passPercentFor($this->main->id)]);
        $this->followingRedirects()->get(route('dashboard'))->assertOk()->assertSee('next 3 days');

        // The institute default still changes branches that have no own value.
        $this->put('/settings', ['teacher_free_slot_days' => 10])->assertSessionHasNoErrors();
        $this->assertSame([3, 10], [Setting::teacherFreeSlotDays($this->isb->id), Setting::teacherFreeSlotDays($this->main->id)]);

        // Blank returns the branch to the default.
        $this->put('/settings/branch', ['branch_teacher_free_slot_days' => '', 'branch_exam_pass_percent' => ''])->assertSessionHasNoErrors();
        $this->assertSame(0, BranchSetting::count());
        $this->assertSame(10, Setting::teacherFreeSlotDays($this->isb->id));

        // All branches: overview card lists every branch and its values, read-only.
        BranchSetting::create(['branch_id' => $this->isb->id, 'key' => 'teacher_free_slot_days', 'value' => '5']);
        $this->workIn('all');
        $this->get('/settings')->assertOk()->assertSee('Branch settings')->assertSee('Islamabad')->assertSee($this->main->name)
            ->assertSee('5 days')->assertSee('Default (10)')->assertDontSee('Settings for Islamabad')
            ->assertDontSee('name="branch_teacher_free_slot_days"', false);
        $this->put('/settings/branch', ['branch_teacher_free_slot_days' => 4])->assertSessionHas('error');
        $this->assertSame('5', BranchSetting::sole()->value);
    }

    public function test_sync_all_users_queues_the_working_branch_people_to_its_machines(): void
    {
        $student = $this->person('student', $this->isb);
        $teacher = $this->person('teacher', $this->isb);
        $other = $this->person('student', $this->main);
        $isbDevice = $this->device($this->isb);

        $this->workIn($this->main);
        $this->from('/attendance')->post('/biometric/resync-all')->assertRedirect('/attendance')->assertSessionHas('error');

        $this->workIn($this->isb);
        $this->get('/attendance')->assertOk()->assertSee('Sync all users')->assertSee(route('biometric.resync-all'), false);
        $this->get(route('biometric.teachers'))->assertOk()->assertSee('Sync all users');
        $this->from('/attendance')->post('/biometric/resync-all')->assertRedirect('/attendance')
            ->assertSessionHas('success', 'Queued again: 1 student, 1 teacher, 0 staff members on 1 machine. The bridge PC sends them on its next run.');
        $queued = BiometricDeviceUser::where('biometric_device_id', $isbDevice->id)->pluck('user_id')->all();
        $this->assertEqualsCanonicalizing([$student->id, $teacher->id], $queued);
        $this->assertNotContains($other->id, BiometricDeviceUser::pluck('user_id')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'biometric_device.resync', 'subject_id' => $isbDevice->id]);

        // Synced rows go back to pending on the next full resend.
        BiometricDeviceUser::query()->update(['status' => 'synced']);
        $this->post('/biometric/resync-all')->assertSessionHas('success');
        $this->assertSame(['pending'], BiometricDeviceUser::distinct()->pluck('status')->all());

        $teacherUser = User::factory()->create(['role' => 'teacher', 'is_active' => true]);
        $this->actingAs($teacherUser)->get('/attendance')->assertOk()->assertDontSee('Sync all users');
        $this->actingAs($teacherUser)->post('/biometric/resync-all')->assertForbidden();
    }

    public function test_sync_all_in_all_branches_sends_every_branch_students_to_their_own_machines(): void
    {
        $isbStudents = [$this->person('student', $this->isb), $this->person('student', $this->isb)];
        $mainStudent = $this->person('student', $this->main);
        $inactive = $this->person('student', $this->main);
        $inactive->forceFill(['is_active' => false])->save();
        $isbDevice = $this->device($this->isb);
        $mainDevice = $this->device($this->main);

        $this->workIn('all');
        $this->post('/biometric/resync-all')->assertSessionHas('success', 'Queued again: 3 students, 0 teachers, 0 staff members on 2 machines. The bridge PC sends them on its next run.');
        $this->assertEqualsCanonicalizing(collect($isbStudents)->pluck('id')->all(),
            BiometricDeviceUser::where('biometric_device_id', $isbDevice->id)->pluck('user_id')->all());
        $this->assertSame([$mainStudent->id], BiometricDeviceUser::where('biometric_device_id', $mainDevice->id)->pluck('user_id')->all());
        // Every synced student got a machine number.
        $this->assertSame(0, User::whereIn('id', [...collect($isbStudents)->pluck('id'), $mainStudent->id])->whereNull('device_employee_no')->count());
    }

    public function test_all_branches_dashboard_uses_each_branch_slot_days_and_shows_a_branch_summary(): void
    {
        BranchSetting::create(['branch_id' => $this->isb->id, 'key' => 'teacher_free_slot_days', 'value' => '3']);
        $course = Course::create(['name' => 'German A1', 'level' => 'A1', 'total_fee' => 1000, 'teacher_per_student_amount' => 0, 'duration_weeks' => 8]);
        $batch = function (Branch $branch, string $name, int $endsIn) use ($course) {
            return Batch::forceCreate(['course_id' => $course->id, 'teacher_id' => $this->person('teacher', $branch)->id, 'name' => $name,
                'start_date' => today()->subMonth(), 'end_date' => today()->addDays($endsIn), 'status' => 'ongoing', 'max_students' => 10, 'branch_id' => $branch->id]);
        };
        $batch($this->main, 'Main ends in 5', 5);
        $batch($this->isb, 'ISB ends in 2', 2);
        $batch($this->isb, 'ISB ends in 5', 5);

        $this->workIn('all');
        $this->followingRedirects()->get(route('dashboard'))->assertOk()
            ->assertSee('Main ends in 5')->assertSee('ISB ends in 2')->assertDontSee('ISB ends in 5')
            ->assertSee('Each branch uses its own days')->assertSee('ISB 3')->assertSee($this->main->code.' 7')
            ->assertSee('Branches at a glance')->assertSee('Islamabad')->assertDontSee('Assign next batch');

        // A specific branch keeps its own days only.
        $this->workIn($this->isb);
        $this->followingRedirects()->get(route('dashboard'))->assertOk()->assertSee('ISB ends in 2')
            ->assertDontSee('Main ends in 5')->assertDontSee('ISB ends in 5')->assertDontSee('Branches at a glance');
    }

    public function test_teacher_list_shows_machine_status_and_sync_like_students(): void
    {
        $teacher = $this->person('teacher', $this->isb);
        $this->workIn($this->isb);
        $this->get('/teachers')->assertOk()->assertSee('Attendance machine')->assertSee('Not confirmed')
            ->assertSee(route('biometric.resync-user', $teacher), false);
    }
}
