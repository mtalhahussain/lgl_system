<?php

namespace Tests\Feature;

use App\Biometric\MachineUserSync;
use App\Models\Attendance;
use App\Models\Batch;
use App\Models\BiometricDevice;
use App\Models\BiometricDeviceUser;
use App\Models\BiometricPunch;
use App\Models\Branch;
use App\Models\ClassSession;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Branch-specific attendance machines. No machine or provider is contacted: punches are posted to the local hook. */
class BranchMachineTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $main;

    private Branch $isb;

    protected function setUp(): void
    {
        parent::setUp();
        MachineUserSync::forgetReady();
        Carbon::setTestNow(Carbon::parse('2026-11-03 10:00:00', config('app.timezone')));
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->main = Branch::sole();
        $this->isb = Branch::create(['name' => 'Islamabad', 'code' => 'ISB']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function device(Branch $branch, string $name): BiometricDevice
    {
        $device = new BiometricDevice(['name' => $name, 'timezone' => 'Asia/Karachi', 'is_active' => true]);
        $device->branch_id = $branch->id;
        $device->save();

        return $device;
    }

    private function person(string $role, Branch $branch, string $code): User
    {
        $user = User::factory()->create(['role' => $role, 'is_active' => true, 'name' => ucfirst($role).' '.$branch->code]);
        $user->forceFill(['branch_id' => $branch->id, 'device_employee_no' => $code])->save();

        return $user;
    }

    private function push(BiometricDevice $device, string $employee, string $time)
    {
        $event = ['ipAddress' => '192.168.1.64', 'dateTime' => $time, 'eventType' => 'AccessControllerEvent',
            'AccessControllerEvent' => ['majorEventType' => 5, 'subEventType' => 75, 'employeeNoString' => $employee, 'attendanceStatus' => 'checkIn']];

        return $this->call('POST', '/biometric/hook/'.$device->webhook_token, [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($event));
    }

    private function classToday(User $teacher, User $student, Branch $branch): ClassSession
    {
        $course = Course::firstOrCreate(['name' => 'German A1', 'level' => 'A1'], ['total_fee' => 300, 'teacher_per_student_amount' => 0, 'duration_weeks' => 8]);
        $batch = Batch::forceCreate(['name' => 'Morning '.$branch->code, 'course_id' => $course->id, 'teacher_id' => $teacher->id,
            'start_date' => '2026-10-01', 'end_date' => '2026-12-31', 'status' => 'ongoing', 'max_students' => 20, 'branch_id' => $branch->id]);
        Enrollment::create(['student_id' => $student->id, 'batch_id' => $batch->id, 'enrollment_date' => '2026-10-01', 'total_fee' => 300, 'status' => 'active']);

        return ClassSession::create(['batch_id' => $batch->id, 'session_date' => '2026-11-03', 'start_time' => '09:00',
            'end_time' => '11:00', 'topic' => 'Greetings', 'status' => 'scheduled']);
    }

    public function test_a_student_is_marked_only_by_machines_of_their_branch(): void
    {
        $mainGate = $this->device($this->main, 'Main gate');
        $isbGate = $this->device($this->isb, 'Islamabad gate');
        $student = $this->person('student', $this->main, '42');
        $session = $this->classToday($this->person('teacher', $this->main, '900'), $student, $this->main);

        $this->push($isbGate, '42', '2026-11-03T08:45:00')->assertOk();
        $this->assertSame('other_branch', BiometricPunch::withoutGlobalScopes()->sole()->result);
        $this->assertSame(0, Attendance::count());

        $this->push($mainGate, '42', '2026-11-03T08:50:00')->assertOk();
        $this->assertSame(['present', $session->id], [Attendance::sole()->status, Attendance::sole()->class_session_id]);
    }

    public function test_people_are_queued_only_to_machines_of_their_branches(): void
    {
        $mainGate = $this->device($this->main, 'Main gate');
        $isbGate = $this->device($this->isb, 'Islamabad gate');
        $sync = app(MachineUserSync::class);

        $student = User::factory()->create(['role' => 'student', 'is_active' => true]);
        $student->forceFill(['branch_id' => $this->isb->id])->save();
        $rows = fn (User $user) => BiometricDeviceUser::where('user_id', $user->id)->get()->mapWithKeys(fn ($row) => [$row->biometric_device_id => $row->action])->all();
        $this->assertSame([$isbGate->id => 'upsert'], array_filter($rows($student), fn ($action) => $action === 'upsert'));

        // A teacher is held by the machines of every branch they teach in.
        $teacher = User::factory()->create(['role' => 'teacher', 'is_active' => true]);
        $this->assertSame([$mainGate->id => 'upsert'], array_filter($rows($teacher), fn ($action) => $action === 'upsert'));
        $teacher->branches()->attach($this->isb);
        $sync->branchesChanged($teacher->fresh());
        $this->assertSame([$mainGate->id => 'upsert', $isbGate->id => 'upsert'], $rows($teacher));
        $teacher->branches()->detach($this->isb);
        $sync->branchesChanged($teacher->fresh());
        $this->assertSame([$mainGate->id => 'upsert', $isbGate->id => 'delete'], $rows($teacher));

        // Full machine resend sends only that branch's people.
        BiometricDeviceUser::query()->delete();
        $sync->queueAll($isbGate);
        $this->assertSame([$student->id], BiometricDeviceUser::where('biometric_device_id', $isbGate->id)->pluck('user_id')->all());
    }

    public function test_machine_pages_show_only_the_working_branch(): void
    {
        $mainGate = $this->device($this->main, 'Main gate');
        $isbGate = $this->device($this->isb, 'Islamabad gate');
        $this->person('student', $this->isb, '77');
        $this->push($isbGate, '77', '2026-11-03T08:45:00')->assertOk();

        $this->actingAs($this->admin)->post(route('branch-context.switch'), ['branch' => (string) $this->main->id]);
        $this->get(route('biometric.index'))->assertOk()->assertSee('Main gate')->assertDontSee('Islamabad gate')->assertDontSee('Student ISB');
        $this->get(route('biometric.bridge-config', $isbGate))->assertNotFound();
        $this->post(route('biometric.resync', $isbGate))->assertNotFound();
        $this->delete(route('biometric.destroy', $isbGate))->assertNotFound();

        $this->post(route('branch-context.switch'), ['branch' => (string) $this->isb->id]);
        $this->get(route('biometric.index'))->assertOk()->assertSee('Islamabad gate')->assertSee('Student ISB');

        // New machines belong to the working branch.
        $this->post(route('biometric.store'), ['name' => 'Islamabad back door', 'timezone' => 'Asia/Karachi'])->assertSessionHasNoErrors();
        $this->assertSame($this->isb->id, BiometricDevice::withoutGlobalScopes()->where('name', 'Islamabad back door')->sole()->branch_id);
        $this->assertNotNull($mainGate->fresh());
    }
}
