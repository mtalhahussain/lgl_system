<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BatchController;
use App\Http\Controllers\BiometricController;
use App\Http\Controllers\CertificateController;
use App\Http\Controllers\ClassSessionController;
use App\Http\Controllers\CourseController;
use App\Http\Controllers\LevelMaterialController;
use App\Http\Controllers\EnrollmentController;
use App\Http\Controllers\EnrollmentPackageController;
use App\Http\Controllers\ExamController;
use App\Http\Controllers\FeeController;
use App\Http\Controllers\InstallmentController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportsController;
use App\Http\Controllers\RequiredPasswordController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\StudentController;
use App\Http\Controllers\TeacherController;
use App\Http\Controllers\WhatsAppReminderController;
use App\Http\Controllers\WhatsAppWebhookController;
use App\Http\Middleware\EnsureActiveAccount;
use App\Http\Middleware\EnsureModuleAccess;
use App\Http\Middleware\EnsurePasswordChanged;
use Illuminate\Support\Facades\Route;

// Meta callback verification must be accessible without a signed-in account.
Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])
    ->name('whatsapp.webhook.verify')->middleware('throttle:60,1');

// Authentication Routes
Route::middleware('guest')->group(function () {
    Route::get('/', [AuthController::class, 'showLoginForm'])->name('login');
    Route::get('/login', [AuthController::class, 'showLoginForm'])->name('login.form');
    Route::post('/login', [AuthController::class, 'login'])->name('login.post');
});

// Public lead capture (no auth; web group gives session + CSRF). Throttled + honeypot.
Route::middleware('throttle:30,1')->group(function () {
    Route::get('/apply', [LeadController::class, 'showApplyForm'])->name('apply.form');
    Route::post('/apply', [LeadController::class, 'storeApply'])->name('apply.store')->middleware('throttle:inquiry-submit');
    Route::get('/apply/thanks', [LeadController::class, 'thanks'])->name('apply.thanks');

    Route::get('/inquiry', [LeadController::class, 'showApplyForm'])->name('inquiry.form')->middleware('signed');
    Route::post('/inquiry', [LeadController::class, 'storeApply'])->name('inquiry.store')->middleware(['signed', 'throttle:inquiry-submit']);

    // Prefilled completion of a qualified lead. Signed, time-limited, status-gated.
    Route::middleware('signed')->group(function () {
        Route::get('/apply/complete/{lead}', [LeadController::class, 'showComplete'])->name('apply.complete');
        Route::post('/apply/complete/{lead}', [LeadController::class, 'storeComplete'])->name('apply.complete.submit');
    });
});

// Authenticated Routes
Route::middleware(['auth', EnsureActiveAccount::class, EnsurePasswordChanged::class, EnsureModuleAccess::class])->group(function () {

    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/change-temporary-password', [RequiredPasswordController::class, 'edit'])->name('password.required');
    Route::put('/change-temporary-password', [RequiredPasswordController::class, 'update'])
        ->name('password.required.update')->middleware('throttle:6,1');

    // Notifications (all authenticated roles)
    Route::get('/notifications/feed', [NotificationController::class, 'feed'])->name('notifications.feed');
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.readAll');
    Route::delete('/notifications/{id}', [NotificationController::class, 'destroy'])->name('notifications.destroy');
    Route::get('/announcements/new', [NotificationController::class, 'createAnnouncement'])->name('notifications.announce')->middleware('role:admin');
    Route::post('/announcements', [NotificationController::class, 'sendAnnouncement'])->name('notifications.announce.send')->middleware('role:admin');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::get('/accounts', [AccountController::class, 'index'])->name('accounts.index')->middleware('role:admin');
    Route::get('/accounts/create', [AccountController::class, 'create'])->name('accounts.create')->middleware('role:admin');
    Route::post('/accounts', [AccountController::class, 'store'])->name('accounts.store')->middleware('role:admin');
    Route::get('/accounts/permissions', [AccountController::class, 'permissions'])->name('accounts.permissions.edit')->middleware('role:admin');
    Route::put('/accounts/permissions', [AccountController::class, 'updatePermissions'])->name('accounts.permissions')->middleware('role:admin');
    Route::patch('/accounts/{user}', [AccountController::class, 'update'])->name('accounts.update')->middleware('role:admin');

    // Leads pipeline (Admin): intake review, qualify, reject, convert to student.
    Route::middleware('role:admin')->group(function () {
        Route::get('/leads', [LeadController::class, 'index'])->name('leads.index');
        Route::get('/leads/create', [LeadController::class, 'create'])->name('leads.create');
        Route::post('/leads', [LeadController::class, 'store'])->name('leads.store');
        Route::get('/leads/{lead}', [LeadController::class, 'show'])->name('leads.show');
        Route::get('/leads/{lead}/edit', [LeadController::class, 'edit'])->name('leads.edit');
        Route::put('/leads/{lead}', [LeadController::class, 'update'])->name('leads.update');
        Route::delete('/leads/{lead}', [LeadController::class, 'destroy'])->name('leads.destroy');
        Route::post('/leads/{lead}/qualify', [LeadController::class, 'qualify'])->name('leads.qualify');
        Route::post('/leads/{lead}/contact', [LeadController::class, 'contact'])->name('leads.contact');
        Route::post('/leads/{lead}/reject', [LeadController::class, 'reject'])->name('leads.reject');
        Route::get('/leads/{lead}/convert', [LeadController::class, 'convert'])->name('leads.convert');
        Route::post('/leads/{lead}/convert', [LeadController::class, 'storeConvert'])->name('leads.convert.store');
    });

    // Dashboard Routes based on role
    Route::get('/dashboard', function () {
        $user = auth()->user();

        switch ($user->role) {
            case 'admin':
                return redirect()->route('admin.dashboard');
            case 'teacher':
                return redirect()->route('teacher.dashboard');
            case 'student':
                return redirect()->route('student.dashboard');
            case 'staff':
                return redirect()->route('staff.dashboard');
            default:
                return redirect()->route('login');
        }
    })->name('dashboard');

    // Role-specific dashboards
    Route::get('/admin/dashboard', [AdminController::class, 'dashboard'])
        ->name('admin.dashboard')->middleware('role:admin');
    Route::get('/staff/dashboard', [AdminController::class, 'staffDashboard'])
        ->name('staff.dashboard')->middleware('role:staff');

    Route::get('/teacher/dashboard', [TeacherController::class, 'dashboard'])
        ->name('teacher.dashboard')->middleware('role:teacher');

    // Student Management Routes
    Route::resource('students', StudentController::class)
        ->middleware('role:admin')->except(['index', 'show']);
    Route::get('/students', [StudentController::class, 'index'])
        ->name('students.index')->middleware('role:admin,teacher');
    Route::get('/students/{student}', [StudentController::class, 'show'])
        ->name('students.show')->middleware('role:admin,teacher,student');
    Route::post('/students/{student}/enroll', [StudentController::class, 'enroll'])
        ->name('students.enroll')->middleware('role:admin');

    // Teacher Management Routes
    Route::post('/teachers/{teacher}/reassign-batches', [TeacherController::class, 'reassignBatches'])
        ->name('teachers.reassign')->middleware('role:admin');
    Route::resource('teachers', TeacherController::class)
        ->middleware('role:admin');

    // Course Management Routes
    Route::resource('courses', CourseController::class)
        ->middleware('role:admin')->except(['index', 'show']);
    Route::get('/courses', [CourseController::class, 'index'])
        ->name('courses.index')->middleware('role:admin,teacher');
    Route::get('/courses/{course}', [CourseController::class, 'show'])
        ->name('courses.show')->middleware('role:admin,teacher');
    Route::post('/courses/{course}/toggle-status', [CourseController::class, 'toggleStatus'])
        ->name('courses.toggle-status')->middleware('role:admin');

    // Level materials (books/PDFs): Admin manages; access checked per material for Teacher/Student.
    Route::post('/courses/{course}/materials', [LevelMaterialController::class, 'store'])
        ->name('materials.store')->middleware('role:admin');
    Route::delete('/materials/{material}', [LevelMaterialController::class, 'destroy'])
        ->name('materials.destroy')->middleware('role:admin');
    Route::get('/materials', [LevelMaterialController::class, 'index'])
        ->name('materials.index')->middleware('role:admin,teacher,student');
    Route::get('/materials/{material}/view', [LevelMaterialController::class, 'view'])
        ->name('materials.view')->middleware('role:admin,teacher,student');
    Route::get('/materials/{material}/download', [LevelMaterialController::class, 'download'])
        ->name('materials.download')->middleware('role:admin,teacher,student');

    // Batch Management Routes
    Route::delete('/batches/{batch}/unused', [BatchController::class, 'deleteUnused'])
        ->name('batches.delete-unused')->middleware('role:admin');
    Route::resource('batches', BatchController::class)
        ->middleware('role:admin')->except(['index', 'show']);
    Route::get('/batches', [BatchController::class, 'index'])
        ->name('batches.index')->middleware('role:admin,teacher');
    Route::get('/batches/{batch}', [BatchController::class, 'show'])
        ->name('batches.show')->middleware('role:admin,teacher');

    // Class Session Management Routes
    Route::resource('class-sessions', ClassSessionController::class)
        ->middleware('role:admin,teacher');
    Route::post('/batches/{batch}/sessions/generate', [ClassSessionController::class, 'generate'])
        ->name('class-sessions.generate')->middleware('role:admin,teacher');
    Route::post('/batches/{batch}/sessions/generate-from-schedule', [ClassSessionController::class, 'generateFromSchedule'])
        ->name('class-sessions.generate-from-schedule')->middleware('role:admin,teacher');
    Route::post('/class-sessions/{classSession}/start', [ClassSessionController::class, 'start'])
        ->name('class-sessions.start')->middleware('role:admin,teacher');
    Route::post('/class-sessions/{classSession}/end', [ClassSessionController::class, 'end'])
        ->name('class-sessions.end')->middleware('role:admin,teacher');
    Route::post('/class-sessions/{classSession}/missed', [ClassSessionController::class, 'markMissed'])
        ->name('class-sessions.missed')->middleware('role:admin,teacher');
    Route::get('/class-sessions/{classSession}/attendance', [ClassSessionController::class, 'markAttendance'])
        ->name('class-sessions.attendance')->middleware('role:admin,teacher');
    Route::post('/class-sessions/{classSession}/attendance', [ClassSessionController::class, 'storeAttendance'])
        ->name('class-sessions.attendance.store')->middleware('role:admin,teacher');

    // Enrollment Management Routes
    Route::get('/enrollment-packages/create', [EnrollmentPackageController::class, 'create'])
        ->name('enrollment-packages.create')->middleware('role:admin');
    Route::post('/enrollment-packages', [EnrollmentPackageController::class, 'store'])
        ->name('enrollment-packages.store')->middleware('role:admin');
    Route::get('/enrollment-packages/{enrollmentPackage}', [EnrollmentPackageController::class, 'show'])
        ->name('enrollment-packages.show')->middleware('role:admin,student');
    Route::resource('enrollments', EnrollmentController::class)
        ->middleware('role:admin')->only(['index', 'create', 'store', 'show']);
    Route::patch('/students/{student}/admissions/{enrollment}', [EnrollmentController::class, 'updateAdmission'])
        ->whereNumber('student')->whereNumber('enrollment')->name('enrollments.update-admission')->middleware('role:admin');
    Route::post('/enrollments/{enrollment}/assign-batch', [EnrollmentController::class, 'assignBatch'])->name('enrollments.assign-batch')->middleware('role:admin');
    Route::post('/enrollments/{enrollment}/transfer', [EnrollmentController::class, 'transfer'])
        ->name('enrollments.transfer')->middleware('role:admin');
    Route::patch('/enrollments/{enrollment}/correct-batch', [EnrollmentController::class, 'correctBatch'])
        ->name('enrollments.correct-batch')->middleware('role:admin');
    Route::patch('/enrollments/{enrollment}/withdraw', [EnrollmentController::class, 'drop'])
        ->name('enrollments.withdraw')->middleware('role:admin');
    Route::patch('/enrollments/{enrollment}/discount', [EnrollmentController::class, 'updateDiscount'])
        ->name('enrollments.discount')->middleware('role:admin');
    Route::get('/level-plans', [\App\Http\Controllers\LevelPlanController::class, 'index'])
        ->name('level-plans.index')->middleware('role:admin');
    Route::post('/level-plans/{plan}/prepare', [\App\Http\Controllers\LevelPlanController::class, 'prepare'])->name('level-plans.prepare')->middleware('role:admin');
    Route::post('/level-plans/{plan}/next', [\App\Http\Controllers\LevelPlanController::class, 'next'])
        ->name('level-plans.next')->middleware('role:admin');
    Route::patch('/level-plans/{plan}/cancel', [\App\Http\Controllers\LevelPlanController::class, 'cancel'])
        ->name('level-plans.cancel')->middleware('role:admin');

    // Fee Management Routes
    Route::post('/enrollments/{enrollment}/payments', [PaymentController::class, 'store'])
        ->name('payments.store')->middleware('role:admin');
    Route::post('/enrollment-charges/{charge}/payments', [PaymentController::class, 'storeCharge'])
        ->name('charges.pay')->middleware('role:admin');
    Route::patch('/enrollment-charges/{charge}/reduce', [PaymentController::class, 'reduceCharge'])
        ->name('charges.reduce')->middleware('role:admin');
    Route::get('/payments/{payment}', [PaymentController::class, 'show'])
        ->name('payments.show')->middleware('role:admin,student');
    Route::post('/payments/{payment}/reverse', [PaymentController::class, 'reverse'])
        ->name('payments.reverse')->middleware('role:admin');
    Route::get('/refunds/{refund}', [PaymentController::class, 'refund'])
        ->name('refunds.show')->middleware('role:admin,student');
    Route::get('/fees', [FeeController::class, 'index'])
        ->name('fees.index')->middleware('role:admin');
    Route::post('/fees/{installment}/pay', [FeeController::class, 'pay'])
        ->name('fees.pay')->middleware('role:admin');
    Route::get('/fees/reports', [FeeController::class, 'reports'])
        ->name('fees.reports')->middleware('role:admin');
    Route::get('/fees/student/{student}', [FeeController::class, 'studentFees'])
        ->name('fees.student')->middleware('role:admin,student');
    Route::get('/fees/batch/{batch}', [FeeController::class, 'batchFees'])
        ->name('fees.batch')->middleware('role:admin');

    // Teacher payroll: Admin manages; a Teacher sees only own dues and slips (scoped in the controller)
    Route::get('/payroll', [PayrollController::class, 'index'])
        ->name('payroll.index')->middleware('role:admin,teacher');
    Route::post('/payroll/salaries', [PayrollController::class, 'storeSalaries'])
        ->name('payroll.salaries')->middleware('role:admin');
    Route::post('/payroll/batches', [PayrollController::class, 'storeBatch'])
        ->name('payroll.batches')->middleware('role:admin');
    Route::get('/payroll/dues/{due}', [PayrollController::class, 'show'])
        ->name('payroll.show')->middleware('role:admin,teacher');
    Route::post('/payroll/dues/{due}/void', [PayrollController::class, 'void'])
        ->name('payroll.void')->middleware('role:admin');
    Route::post('/payroll/dues/{due}/payouts', [PayrollController::class, 'pay'])
        ->name('payroll.pay')->middleware('role:admin');
    Route::get('/payroll/payouts/{payout}', [PayrollController::class, 'slip'])
        ->name('payroll.slip')->middleware('role:admin,teacher');
    Route::get('/payroll/payouts/{payout}/pdf', [PayrollController::class, 'slipPdf'])
        ->name('payroll.slip.pdf')->middleware('role:admin,teacher');
    Route::post('/payroll/payouts/{payout}/reverse', [PayrollController::class, 'reverse'])
        ->name('payroll.reverse')->middleware('role:admin');

    // Non-teaching staff (no sign-in): Admin only; listed on the Users page.
    Route::get('/staff/create', [StaffController::class, 'create'])->name('staff.create')->middleware('role:admin');
    Route::post('/staff', [StaffController::class, 'store'])->name('staff.store')->middleware('role:admin');
    Route::get('/staff/{staff}', [StaffController::class, 'show'])->name('staff.show')->middleware('role:admin')->whereNumber('staff');
    Route::get('/staff/{staff}/edit', [StaffController::class, 'edit'])->name('staff.edit')->middleware('role:admin');
    Route::put('/staff/{staff}', [StaffController::class, 'update'])->name('staff.update')->middleware('role:admin');

    // WhatsApp fee reminders (Meta Cloud API): Admin only.
    Route::get('/whatsapp', [WhatsAppReminderController::class, 'index'])->name('whatsapp.index')->middleware('role:admin');
    Route::get('/whatsapp/usage', [WhatsAppReminderController::class, 'usage'])->name('whatsapp.usage')->middleware('role:admin');
    Route::put('/whatsapp/settings', [WhatsAppReminderController::class, 'updateSettings'])->name('whatsapp.settings')->middleware('role:admin');
    Route::put('/whatsapp/branch', [WhatsAppReminderController::class, 'updateBranch'])->name('whatsapp.branch')->middleware('role:admin');
    Route::post('/whatsapp/test', [WhatsAppReminderController::class, 'test'])->name('whatsapp.test')->middleware(['role:admin', 'throttle:10,1']);
    Route::post('/whatsapp/costs/sync', [WhatsAppReminderController::class, 'syncCosts'])->name('whatsapp.costs.sync')->middleware(['role:admin', 'throttle:6,1']);
    Route::post('/enrollments/{enrollment}/whatsapp-reminder', [WhatsAppReminderController::class, 'sendForEnrollment'])
        ->name('whatsapp.enrollment')->middleware(['role:admin', 'throttle:30,1']);

    // Installment Management Routes
    Route::get('/installments/create', [InstallmentController::class, 'create'])
        ->name('installments.create')->middleware('role:admin');
    Route::post('/installments', [InstallmentController::class, 'store'])
        ->name('installments.store')->middleware('role:admin');
    Route::get('/enrollments/{enrollment}/details', [InstallmentController::class, 'getEnrollmentDetails'])
        ->name('enrollments.details')->middleware('role:admin');

    // Attendance Routes
    Route::get('/attendance', [AttendanceController::class, 'index'])
        ->name('attendance.index')->middleware('role:admin,teacher');
    Route::get('/attendance/create', [AttendanceController::class, 'create'])
        ->name('attendance.create')->middleware('role:admin,teacher');
    Route::post('/attendance', [AttendanceController::class, 'store'])
        ->name('attendance.store')->middleware('role:admin,teacher');
    Route::get('/attendance/{session}', [AttendanceController::class, 'show'])->whereNumber('session')
        ->name('attendance.show')->middleware('role:admin,teacher');
    Route::post('/attendance/mark', [AttendanceController::class, 'mark'])
        ->name('attendance.mark')->middleware('role:admin,teacher');
    Route::get('/attendance/reports', [AttendanceController::class, 'reports'])
        ->name('attendance.reports')->middleware('role:admin,teacher');
    Route::get('/attendance/student/{student}', [AttendanceController::class, 'studentAttendance'])
        ->name('attendance.student')->middleware('role:admin,teacher,student');

    // Attendance machine (Hikvision push): Admin only. The machine push endpoint is in routes/biometric.php.
    Route::get('/biometric', [BiometricController::class, 'index'])
        ->name('biometric.index')->middleware('role:admin');
    Route::post('/biometric/devices', [BiometricController::class, 'store'])
        ->name('biometric.store')->middleware('role:admin');
    Route::put('/biometric/devices/{device}', [BiometricController::class, 'update'])
        ->name('biometric.update')->middleware('role:admin');
    Route::delete('/biometric/devices/{device}', [BiometricController::class, 'destroy'])
        ->name('biometric.destroy')->middleware('role:admin');
    Route::post('/biometric/devices/{device}/token', [BiometricController::class, 'regenerate'])
        ->name('biometric.regenerate')->middleware('role:admin');
    Route::get('/biometric/teachers', [BiometricController::class, 'teachers'])
        ->name('biometric.teachers')->middleware('role:admin');
    Route::post('/biometric/devices/{device}/resync', [BiometricController::class, 'resync'])
        ->name('biometric.resync')->middleware('role:admin');
    Route::post('/biometric/devices/{device}/bridge-token', [BiometricController::class, 'regenerateBridge'])
        ->name('biometric.bridge-token')->middleware('role:admin');
    Route::get('/biometric/devices/{device}/bridge-config', [BiometricController::class, 'bridgeConfig'])
        ->name('biometric.bridge-config')->middleware('role:admin');
    Route::get('/biometric/bridge-script', [BiometricController::class, 'bridgeScript'])
        ->name('biometric.bridge-script')->middleware('role:admin');
    Route::post('/biometric/resync-all', [BiometricController::class, 'resyncAll'])
        ->name('biometric.resync-all')->middleware(['role:admin', 'throttle:6,1']);
    Route::post('/people/{user}/resync-machine', [BiometricController::class, 'resyncUser'])
        ->name('biometric.resync-user')->middleware('role:admin');

    // Expenses (U180): Admin, or Staff with the Expenses permission. Profit & loss is Admin only (includes salaries).
    Route::get('/expenses', [\App\Http\Controllers\ExpenseController::class, 'index'])->name('expenses.index')->middleware('role:admin');
    Route::get('/expenses/create', [\App\Http\Controllers\ExpenseController::class, 'create'])->name('expenses.create')->middleware('role:admin');
    Route::post('/expenses', [\App\Http\Controllers\ExpenseController::class, 'store'])->name('expenses.store')->middleware('role:admin');
    Route::post('/expenses/{expense}/void', [\App\Http\Controllers\ExpenseController::class, 'void'])->name('expenses.void')->middleware('role:admin');
    Route::get('/expenses/categories', [\App\Http\Controllers\ExpenseController::class, 'categories'])->name('expenses.categories')->middleware('role:admin');
    Route::post('/expenses/categories', [\App\Http\Controllers\ExpenseController::class, 'storeCategory'])->name('expenses.categories.store')->middleware('role:admin');
    Route::put('/expenses/categories/{category}', [\App\Http\Controllers\ExpenseController::class, 'updateCategory'])->name('expenses.categories.update')->middleware('role:admin');
    Route::get('/reports/profit-loss', [\App\Http\Controllers\ProfitLossController::class, 'show'])->name('reports.profit-loss')->middleware('role:admin');

    // Contacts phone book (U181): Admin, or Staff with the Contacts permission. Institute-wide; private entries stay with their creator.
    Route::get('/contacts', [\App\Http\Controllers\ContactController::class, 'index'])->name('contacts.index')->middleware('role:admin');
    Route::get('/contacts/create', [\App\Http\Controllers\ContactController::class, 'create'])->name('contacts.create')->middleware('role:admin');
    Route::post('/contacts', [\App\Http\Controllers\ContactController::class, 'store'])->name('contacts.store')->middleware('role:admin');
    Route::get('/contacts/{contact}/edit', [\App\Http\Controllers\ContactController::class, 'edit'])->name('contacts.edit')->middleware('role:admin');
    Route::put('/contacts/{contact}', [\App\Http\Controllers\ContactController::class, 'update'])->name('contacts.update')->middleware('role:admin');
    Route::delete('/contacts/{contact}', [\App\Http\Controllers\ContactController::class, 'destroy'])->name('contacts.destroy')->middleware('role:admin');

    // Branch management: Admin only, never grantable to Staff (U170).
    Route::post('/branch-context', [\App\Http\Controllers\BranchContextController::class, 'switch'])->name('branch-context.switch')->middleware('role:admin');
    Route::get('/branches', [\App\Http\Controllers\BranchController::class, 'index'])->name('branches.index')->middleware('role:admin');
    Route::get('/branches/create', [\App\Http\Controllers\BranchController::class, 'create'])->name('branches.create')->middleware('role:admin');
    Route::post('/branches', [\App\Http\Controllers\BranchController::class, 'store'])->name('branches.store')->middleware('role:admin');
    Route::get('/branches/{branch}/edit', [\App\Http\Controllers\BranchController::class, 'edit'])->name('branches.edit')->middleware('role:admin');
    Route::put('/branches/{branch}', [\App\Http\Controllers\BranchController::class, 'update'])->name('branches.update')->middleware('role:admin');
    Route::patch('/branches/{branch}/active', [\App\Http\Controllers\BranchController::class, 'toggle'])->name('branches.toggle')->middleware('role:admin');
    Route::delete('/branches/{branch}', [\App\Http\Controllers\BranchController::class, 'destroy'])->name('branches.destroy')->middleware('role:admin');

    Route::get('/settings/certificate-paragraphs', [\App\Http\Controllers\CertificateParagraphController::class, 'edit'])
        ->name('settings.certificate-paragraphs.edit')->middleware('role:admin');
    Route::put('/settings/certificate-paragraphs', [\App\Http\Controllers\CertificateParagraphController::class, 'update'])
        ->name('settings.certificate-paragraphs.update')->middleware('role:admin');

    // Certificate Routes
    Route::get('/certificates', [CertificateController::class, 'create'])
        ->name('certificates.index')->middleware('role:admin');
    Route::post('/certificates', [CertificateController::class, 'store'])
        ->name('certificates.store')->middleware('role:admin');
    Route::get('/certificates/{certificate}/print', [CertificateController::class, 'print'])
        ->name('certificates.print')->middleware('role:admin,student');
    Route::get('/certificates/{certificate}/pdf', [CertificateController::class, 'pdf'])
        ->name('certificates.pdf')->middleware('role:admin,student');
    Route::post('/certificates/{certificate}/revoke', [CertificateController::class, 'revoke'])
        ->name('certificates.revoke')->middleware('role:admin');

    // Exam Routes
    Route::post('/exams/{exam}/materials', [\App\Http\Controllers\ExamMaterialController::class, 'store'])
        ->name('exams.materials.store')->middleware('role:admin,teacher');
    Route::patch('/exam-materials/{material}/visibility', [\App\Http\Controllers\ExamMaterialController::class, 'visibility'])
        ->name('exams.materials.visibility')->middleware('role:admin,teacher');
    Route::get('/exam-materials/{material}', [\App\Http\Controllers\ExamMaterialController::class, 'file'])
        ->name('exams.materials.file')->middleware('role:admin,teacher,student');

    Route::get('/exams', [ExamController::class, 'index'])
        ->name('exams.index')->middleware('role:admin,teacher');
    Route::get('/exams/progress', [ExamController::class, 'progress'])
        ->name('exams.progress')->middleware('role:admin,teacher');
    Route::get('/exams/create', [ExamController::class, 'create'])
        ->name('exams.create')->middleware('role:admin,teacher');
    Route::post('/exams', [ExamController::class, 'store'])
        ->name('exams.store')->middleware('role:admin,teacher');
    Route::get('/exams/{exam}/edit', [ExamController::class, 'edit'])
        ->name('exams.edit')->middleware('role:admin');
    Route::put('/exams/{exam}', [ExamController::class, 'update'])
        ->name('exams.update')->middleware('role:admin');
    Route::get('/exams/{exam}', [ExamController::class, 'show'])
        ->name('exams.show')->middleware('role:admin,teacher');
    Route::post('/exams/{exam}/results', [ExamController::class, 'saveResults'])
        ->name('exams.results.store')->middleware('role:admin,teacher');

    // Reports Routes
    Route::get('/reports', [ReportsController::class, 'index'])
        ->name('reports.index')->middleware('role:admin');
    Route::get('/reports/{type}', [ReportsController::class, 'generate'])
        ->name('reports.generate')->middleware('role:admin');

    // Settings Routes
    Route::get('/settings', [SettingController::class, 'index'])
        ->name('settings.index')->middleware('role:admin');
    Route::put('/settings', [SettingController::class, 'update'])
        ->name('settings.update')->middleware('role:admin');
    Route::put('/settings/branch', [SettingController::class, 'updateBranch'])
        ->name('settings.branch')->middleware('role:admin');

    // Student Routes (accessible only to students)
    Route::middleware('role:student')->group(function () {
        Route::get('/student/dashboard', [StudentController::class, 'dashboard'])
            ->name('student.dashboard');
        Route::get('/student/attendance', [AttendanceController::class, 'myAttendance'])
            ->name('student.attendance');
        Route::get('/student/timetable', [StudentController::class, 'timetable'])
            ->name('student.timetable');
        Route::get('/student/results', [ExamController::class, 'studentResults'])
            ->name('student.results');
        Route::post('/student/sessions/{session}/join', [AttendanceController::class, 'joinOnline'])
            ->name('student.session.join');
    });
});
