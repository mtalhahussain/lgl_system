<?php

namespace App\Http\Controllers;

use App\Models\Batch;
use App\Models\TeacherDue;
use App\Models\TeacherPayout;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\PayrollService;
use App\Support\ListQuery;
use App\Support\Money;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;

class PayrollController extends Controller
{
    // Posted (non-reversed) payout total for a due, usable inside teacher_dues queries.
    private const PAID_SQL = '(SELECT COALESCE(SUM(p.amount), 0) FROM teacher_payouts p WHERE p.teacher_due_id = teacher_dues.id
        AND NOT EXISTS (SELECT 1 FROM teacher_payout_reversals r WHERE r.teacher_payout_id = p.id))';

    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware('role:admin')->except(['index', 'show', 'slip', 'slipPdf']);
        $this->middleware('role:admin,teacher')->only(['index', 'show', 'slip', 'slipPdf']);
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();
        $batchPay = $user->isTeacher() && $user->salary_type === 'per_student';
        // Include earlier teaching shares even after another teacher takes over the batch.
        $earningBatches = $batchPay ? Batch::with('course:id,level')
            ->where(fn ($query) => $query->where('teacher_id', $user->id)
                ->orWhereIn('id', TeacherDue::select('batch_id')->where('teacher_id', $user->id)->where('kind', 'batch')))
            ->orderByDesc('end_date')->orderBy('name')->get(['id', 'name', 'course_id']) : collect();
        $levels = $earningBatches->pluck('course.level')->filter()->unique()->sort()->mapWithKeys(fn ($level) => [$level => $level]);
        $teachers = $isAdmin ? User::whereIn('role', User::PAID_ROLES)->orderBy('name')->pluck('name', 'id') : collect();
        $kinds = ['salary' => 'Salary', 'batch' => 'Per student (batch)'];
        $states = $batchPay ? ['due' => 'Unpaid', 'partial' => 'Partially paid', 'paid' => 'Fully paid', 'void' => 'Voided']
            : ['outstanding' => 'Outstanding', 'paid' => 'Fully paid', 'void' => 'Voided'];
        $year = (int) $request->integer('year');
        $month = (int) $request->integer('month');
        $hasPeriod = ! $batchPay && $year >= 2000 && $year <= 2100 && $month >= 1 && $month <= 12;
        $period = $hasPeriod ? sprintf('%04d-%02d', $year, $month) : null;
        $list = ListQuery::for(TeacherDue::with(['teacher:id,name', 'batch:id,name,course_id,end_date', 'batch.course:id,level', 'payouts.reversal'])
            ->when(! $isAdmin, fn ($query) => $query->where('teacher_id', $user->id))
            ->when($period, fn ($query) => $query->where('period', $period)), $request)
            ->filter('teacher_id', fn ($query, $id) => $query->where('teacher_id', $id), $teachers->keys()->all())
            ->filter('kind', fn ($query, $kind) => $query->where('kind', $kind), $batchPay ? [] : array_keys($kinds))
            ->filter('batch_id', fn ($query, $id) => $query->where('batch_id', $id), $earningBatches->pluck('id')->all())
            ->filter('level', fn ($query, $level) => $query->whereHas('batch.course', fn ($course) => $course->where('level', $level)), $levels->keys()->all())
            ->filter('state', fn ($query, $state) => match ($state) {
                'due' => $query->whereNull('voided_at')->whereRaw(self::PAID_SQL.' = 0'),
                'partial' => $query->whereNull('voided_at')->whereRaw(self::PAID_SQL.' > 0')->whereRaw('teacher_dues.amount > '.self::PAID_SQL),
                'void' => $query->whereNotNull('voided_at'),
                'paid' => $query->whereNull('voided_at')->whereRaw('teacher_dues.amount <= '.self::PAID_SQL),
                'outstanding' => $query->whereNull('voided_at')->whereRaw('teacher_dues.amount > '.self::PAID_SQL),
            }, array_keys($states))
            ->sorts(['created' => 'created_at', 'amount' => 'amount',
                'teacher' => fn ($query, $direction) => $query->orderBy(User::select('name')->whereColumn('users.id', 'teacher_dues.teacher_id'), $direction)], '-created');
        if ($isAdmin) {
            $list->search(['teacher.name', 'teacher.email']);
        }
        if ($list->wantsCsv()) {
            return $list->csv('payroll', ['Person' => fn ($due) => $due->teacher?->name, 'For' => fn ($due) => $due->label(),
                'Students' => fn ($due) => $due->student_count, 'Amount' => fn ($due) => $due->amount,
                'Paid' => fn ($due) => Money::decimal($due->paidMinor()), 'Outstanding' => fn ($due) => Money::decimal($due->outstandingMinor()),
                'Status' => fn ($due) => $due->state(), 'Created' => fn ($due) => $due->created_at?->toDateString()]);
        }
        $open = $list->totalsQuery()->whereNull('voided_at')->get();
        if ($batchPay) {
            $kpis = [
                ['label' => 'Total earnings', 'value' => currency_format(Money::decimal($open->sum(fn ($due) => Money::minor($due->amount)))), 'icon' => 'fa-coins'],
                ['label' => 'Paid', 'value' => currency_format(Money::decimal($open->sum(fn ($due) => $due->paidMinor()))), 'icon' => 'fa-check-circle'],
                ['label' => 'Outstanding', 'value' => currency_format(Money::decimal($open->sum(fn ($due) => $due->outstandingMinor()))), 'icon' => 'fa-wallet'],
            ];
            $filters = [
                ['name' => 'batch_id', 'label' => 'Batch', 'options' => $earningBatches->mapWithKeys(fn ($batch) => [
                    $batch->id => $batch->name.' ('.$batch->course->level.')',
                ])],
                ['name' => 'level', 'label' => 'Level', 'options' => $levels],
                ['name' => 'state', 'label' => 'Payment status', 'options' => $states],
            ];
        } else {
            $paidStart = $hasPeriod ? Carbon::create($year, $month, 1)->startOfMonth() : now()->startOfMonth();
            $paidEnd = $hasPeriod ? $paidStart->copy()->endOfMonth() : null;
            $paid = TeacherPayout::posted()->where('paid_at', '>=', $paidStart)
                ->when($paidEnd, fn ($query) => $query->where('paid_at', '<=', $paidEnd))
                ->when(! $isAdmin, fn ($query) => $query->whereHas('due', fn ($due) => $due->where('teacher_id', $user->id)))
                ->pluck('amount')->sum(fn ($amount) => Money::minor((string) $amount));
            $kpis = [['label' => 'Dues', 'value' => $list->counts()['total'], 'icon' => 'fa-file-invoice-dollar'],
                ['label' => 'Outstanding', 'value' => currency_format(Money::decimal($open->sum(fn ($due) => $due->outstandingMinor()))), 'icon' => 'fa-wallet'],
                ['label' => $hasPeriod ? 'Paid in '.$paidStart->format('M Y') : 'Paid this month',
                    'value' => currency_format(Money::decimal($paid)), 'icon' => 'fa-coins', 'note' => 'Excluding reversed payouts']];
            $filters = array_values(array_filter([
                $isAdmin ? ['name' => 'teacher_id', 'label' => 'Person', 'options' => $teachers] : null,
                ['name' => 'year', 'label' => 'Year', 'options' => self::payrollYears()],
                ['name' => 'month', 'label' => 'Month', 'options' => FeeController::MONTHS],
                ['name' => 'kind', 'label' => 'Type', 'options' => $kinds],
                ['name' => 'state', 'label' => 'Status', 'options' => $states],
            ]));
        }
        // Completed per-student batches not yet paid as a whole batch (monthly-paid batches show and explain on submit).
        $eligibleBatches = $isAdmin ? Batch::with(['teacher:id,name,per_student_amount'])
            ->withCount(['enrollments as finished_students' => fn ($query) => $query->whereIn('status', ['active', 'completed'])])
            ->where('status', 'completed')
            ->where(fn ($q) => $q->whereHas('teacher', fn ($teacher) => $teacher->where('salary_type', 'per_student'))
                ->orWhereHas('classSessions', fn ($classes) => $classes->where('status', 'completed')
                    ->whereIn('taught_by', User::select('id')->where('salary_type', 'per_student')))
                ->orWhereIn('id', \App\Models\AuditLog::select('subject_id')->where('subject_type', 'batch')
                    ->whereIn('action', ['batch.teacher_reassigned', 'batch.updated'])
                    ->whereIn('changes->before->teacher_id', User::select('id')->where('salary_type', 'per_student'))))
            ->whereNotIn('id', TeacherDue::whereNotNull('active_key')->where('kind', 'batch')->whereNull('period')->select('batch_id'))
            ->orderByDesc('end_date')->orderBy('name')->get(['id', 'name', 'teacher_id', 'course_id', 'end_date']) : collect();

        return view('payroll.index', ['dues' => $list->paginate(), 'kpis' => $kpis, 'filters' => $filters,
            'isAdmin' => $isAdmin, 'batchPay' => $batchPay, 'paymentStates' => $states, 'eligibleBatches' => $eligibleBatches]);
    }

    /** Year options for the payroll filter, drawn from the recorded due periods, newest first. */
    private static function payrollYears(): array
    {
        $years = TeacherDue::whereNotNull('period')->distinct()->pluck('period')
            ->map(fn ($period) => (int) substr($period, 0, 4))
            ->push((int) today()->year)->unique()->sortDesc()->values()->all();

        return array_combine($years, $years);
    }

    public function show(Request $request, TeacherDue $due)
    {
        $this->authorizeDue($request->user(), $due);
        $due->load(['teacher:id,name,employee_id', 'batch:id,name', 'payouts.reversal']);

        $students = $related = collect();
        if ($request->user()->isAdmin() && $due->batch_calculation) {
            $students = \App\Models\Enrollment::with('student:id,name')->whereIn('id', array_column($due->batch_calculation['lines'], 'enrollment'))->get()->keyBy('id');
            if (! $due->voided_at && $due->batch_calculation['teachers'] > 1) {
                $related = TeacherDue::open()->with('teacher:id,name')->where('batch_id', $due->batch_id)
                    ->whereNull('period')->whereKeyNot($due->id)->get();
            }
        }

        return view('payroll.show', ['due' => $due, 'methods' => PayrollService::METHODS, 'students' => $students, 'related' => $related]);
    }

    public function storeSalaries(Request $request, PayrollService $service)
    {
        $data = $request->validate(['period' => 'required|date_format:Y-m']);
        $result = $service->generateMonth($data['period'], $request->user());

        return redirect()->route('payroll.index')->with('success', "Salaries: {$result['salaries']['created']} created, {$result['salaries']['skipped']} already existed. "
            .'Per-student teachers are paid per completed batch below.');
    }

    public function storeBatch(Request $request, PayrollService $service)
    {
        $data = $request->validate(['batch_id' => 'required|integer|exists:batches,id']);
        $due = $service->generateBatchDue((int) $data['batch_id'], $request->user());

        return redirect()->route('payroll.show', $due)->with('success', $due->batch_calculation['teachers'] > 1
            ? 'Earnings generated for '.$due->batch_calculation['teachers'].' teachers.' : 'Teacher earning generated for the completed batch.');
    }

    public function void(Request $request, TeacherDue $due, PayrollService $service)
    {
        $data = $request->validate(['reason' => 'required|string|min:5|max:1000']);
        $service->void($due, $request->user(), $data['reason']);

        return redirect()->route('payroll.show', $due)->with('success', 'Due voided. It can now be generated again.');
    }

    public function pay(Request $request, TeacherDue $due, PayrollService $service)
    {
        $data = $request->validate(['amount' => 'required|decimal:0,2|gt:0|max:99999999.99',
            'method' => 'required|in:'.implode(',', array_keys(PayrollService::METHODS)), 'reference' => 'nullable|string|max:255',
            'submission_key' => 'required|string|min:16|max:64']);
        $payout = $service->pay($due->id, (string) $data['amount'], $data['method'], $data['submission_key'], $request->user(), $data['reference'] ?? null);

        if ($due->teacher_id) {
            app(NotificationService::class)->toUser($due->teacher_id, [
                'type' => 'payout', 'icon' => 'fa-hand-holding-dollar', 'level' => 'success',
                'title' => 'Salary paid',
                'body' => 'A payout of '.currency_format($data['amount']).' has been recorded to you.',
                'url' => route('payroll.slip', $payout),
            ]);
        }

        return redirect()->route('payroll.slip', $payout)->with('success', 'Payout recorded.');
    }

    public function slip(Request $request, TeacherPayout $payout)
    {
        $payout->load(['due', 'reversal']);
        $this->authorizeDue($request->user(), $payout->due);

        return view('payroll.slip', compact('payout'));
    }

    public function slipPdf(Request $request, TeacherPayout $payout)
    {
        $payout->load(['due', 'reversal']);
        $this->authorizeDue($request->user(), $payout->due);

        $pdf = Pdf::loadView('payroll.slip-pdf', compact('payout'))->setPaper('a5', 'portrait');
        $name = 'payslip-'.$payout->voucher_number.'.pdf';

        return $request->boolean('download') ? $pdf->download($name) : $pdf->stream($name);
    }

    public function reverse(Request $request, TeacherPayout $payout, PayrollService $service)
    {
        $data = $request->validate(['reason' => 'required|string|min:5|max:1000']);
        $service->reverse($payout, $request->user(), $data['reason']);

        return redirect()->route('payroll.slip', $payout)->with('success', 'Payout reversed. Original slip retained.');
    }

    private function authorizeDue(User $user, TeacherDue $due): void
    {
        abort_unless($user->isAdmin() || ($user->isTeacher() && (int) $due->teacher_id === (int) $user->id), 403);
    }
}
