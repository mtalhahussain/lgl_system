<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\BatchExam;
use App\Models\BiometricDevice;
use App\Models\Branch;
use App\Models\ClassSession;
use App\Models\Course;
use App\Models\EnrollmentCharge;
use App\Models\Lead;
use App\Models\RolePermission;
use App\Models\StudentCertificate;
use App\Models\TeacherDue;
use App\Models\User;
use App\Services\EnrollmentService;
use App\Services\PaymentService;
use App\Services\PayrollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Route-list sweep: every Admin route that takes a record ID is called (any method) with
 * an Islamabad record while working in Main. None may succeed.
 */
class BranchHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $main;

    private Branch $isb;

    /** @var array<string, mixed> route parameter name => Islamabad record */
    private array $foreign = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->main = Branch::sole();
        $this->isb = Branch::create(['name' => 'Islamabad', 'code' => 'ISB']);

        $person = function (string $role, array $extra = []) {
            $user = User::factory()->create(['role' => $role, 'is_active' => true] + $extra);
            $user->forceFill(['branch_id' => $this->isb->id])->save();

            return $user;
        };
        $teacher = $person('teacher', ['salary_type' => 'monthly', 'monthly_salary' => '100.00']);
        $student = $person('student');
        $staff = $person('staff', ['designation' => 'Guard']);
        $course = Course::create(['name' => 'German A1', 'level' => 'A1', 'total_fee' => '100.00',
            'teacher_per_student_amount' => 0, 'duration_weeks' => 12, 'is_active' => true]);
        $batch = Batch::forceCreate(['course_id' => $course->id, 'teacher_id' => $teacher->id, 'name' => 'Batch ISB',
            'start_date' => today(), 'status' => 'ongoing', 'max_students' => 10, 'branch_id' => $this->isb->id]);
        $enrollment = app(EnrollmentService::class)->enrollStudent($student->id, $batch->id, 0, 2);
        $payment = app(PaymentService::class)->pay($enrollment->id, '10.00', 'cash', (string) Str::uuid(), $this->admin);
        $lead = new Lead(['name' => 'Lead ISB', 'phone' => '03001234567', 'status' => 'new']);
        $lead->branch_id = $this->isb->id;
        $lead->save();
        $session = ClassSession::create(['batch_id' => $batch->id, 'session_date' => today(), 'start_time' => '09:00',
            'end_time' => '10:00', 'topic' => 'Intro', 'status' => 'scheduled']);
        $device = new BiometricDevice(['name' => 'Islamabad gate', 'timezone' => 'Asia/Karachi', 'is_active' => true]);
        $device->branch_id = $this->isb->id;
        $device->save();
        $due = TeacherDue::create(['teacher_id' => $teacher->id, 'kind' => 'salary', 'period' => now()->format('Y-m'),
            'rate' => '100.00', 'amount' => '100.00', 'active_key' => 'salary:'.$teacher->id.':x', 'created_by' => $this->admin->id, 'created_at' => now()]);
        $payout = app(PayrollService::class)->pay($due->id, '10.00', 'cash', str_repeat('p', 20), $this->admin);
        $charge = EnrollmentCharge::create(['enrollment_id' => $enrollment->id, 'type' => 'admission', 'amount' => '5.00',
            'created_by' => $this->admin->id, 'created_at' => now()]);
        $certificate = StudentCertificate::create(['student_id' => $student->id, 'student_name' => $student->name, 'level' => 'A1',
            'completion_date' => today(), 'certificate_number' => 'LGL-A1-ISB-1', 'issued_by' => $this->admin->id, 'issued_at' => now()]);
        $exam = BatchExam::forceCreate(['batch_id' => $batch->id, 'name' => 'Quiz', 'type' => 'quiz', 'exam_date' => today(), 'status' => 'scheduled']);

        $this->foreign = ['student' => $student, 'teacher' => $teacher, 'staff' => $staff, 'user' => $student, 'batch' => $batch,
            'enrollment' => $enrollment, 'payment' => $payment, 'lead' => $lead, 'classSession' => $session, 'class_session' => $session,
            'device' => $device, 'due' => $due, 'payout' => $payout, 'charge' => $charge, 'certificate' => $certificate,
            'exam' => $exam, 'installment' => $enrollment->feeInstallments()->first()];
    }

    public function test_no_admin_route_accepts_a_record_of_another_branch(): void
    {
        $this->actingAs($this->admin)->post(route('branch-context.switch'), ['branch' => (string) $this->main->id]);
        $checked = 0;
        $leaks = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $middleware = implode(',', $route->gatherMiddleware());
            $params = $route->parameterNames();
            if (! $params || ! preg_match('/role:[a-z,]*admin/', $middleware) || array_diff($params, array_keys($this->foreign))) {
                continue;
            }
            $url = route($route->getName(), collect($params)->mapWithKeys(fn ($name) => [$name => $this->foreign[$name]])->all());
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $status = $this->call($method, $url, ['_branch' => 'b'.$this->main->id])->getStatusCode();
                $checked++;
                if (! in_array($status, [403, 404], true)) {
                    $leaks[] = "{$method} {$route->getName()} → {$status}";
                }
            }
        }
        $this->assertGreaterThan(60, $checked);
        $this->assertSame([], $leaks, 'Routes that accepted another branch\'s record');

        // Totals and recent lists of the working branch do not include Islamabad records.
        $this->get(route('admin.dashboard'))->assertOk()->assertDontSee('Batch ISB')->assertDontSee('Lead ISB');
        $this->get(route('fees.index'))->assertOk()->assertDontSee($this->foreign['payment']->receipt_number);
        $this->get(route('reports.index'))->assertOk()->assertDontSee('Batch ISB');
    }

    public function test_staff_sweep_matches_admin(): void
    {
        $staff = User::factory()->create(['role' => 'staff', 'is_active' => true]);
        $grants = collect(config('modules.staff'))->map(fn ($module) => array_fill_keys(array_keys($module['actions']), '1'))->all();
        $this->actingAs($this->admin)->put('/accounts/permissions', ['permissions' => ['staff' => $grants]]);
        RolePermission::flushCache();
        $this->actingAs($staff);
        foreach (['students.show' => 'student', 'batches.show' => 'batch', 'enrollments.show' => 'enrollment', 'payments.show' => 'payment', 'leads.show' => 'lead'] as $name => $param) {
            $this->get(route($name, $this->foreign[$param]))->assertNotFound();
        }
    }
}
