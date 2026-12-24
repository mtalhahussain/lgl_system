<?php

namespace App\Http\Controllers;

use App\Models\Batch;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\FeeInstallment;
use App\Models\FeeRefund;
use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\OverviewService;
use App\Services\PaymentService;
use App\Support\ListQuery;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class FeeController extends Controller
{
    /** Adds the unpaid multi-level package charge to the level balance when sorting. */
    private const PACKAGE_BALANCE_SQL = " + COALESCE((SELECT SUM(c.amount - COALESCE(c.reduced_amount, 0)) FROM enrollment_charges c WHERE c.enrollment_id = enrollments.id AND c.type = 'plan'), 0)"
        ." - COALESCE((SELECT SUM(p.amount) FROM payments p JOIN enrollment_charges c ON c.id = p.enrollment_charge_id WHERE c.enrollment_id = enrollments.id AND c.type = 'plan'"
        .' AND NOT EXISTS (SELECT 1 FROM payment_reversals r WHERE r.payment_id = p.id)), 0)'
        ." + COALESCE((SELECT SUM(f.amount) FROM fee_refunds f JOIN enrollment_charges c ON c.id = f.enrollment_charge_id WHERE c.enrollment_id = enrollments.id AND c.type = 'plan'), 0)";

    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware('role:admin')->except('studentFees');
    }

    public function index(Request $request)
    {
        return $this->ledger($request);
    }

    public function studentFees(Request $request, User $student)
    {
        abort_unless($student->isStudent(), 404);
        $this->authorize('viewFinancials', $student);

        return $this->ledger($request, $student);
    }

    public function batchFees(Request $request, Batch $batch)
    {
        return $this->ledger($request, null, $batch);
    }

    private function ledger(Request $request, ?User $student = null, ?Batch $batch = null)
    {
        abort_unless(Schema::hasTable('payments'), 503, 'Fee collection is temporarily unavailable. Contact the administrator.');
        $global = ! $student && ! $batch;
        $batches = $global ? Batch::orderBy('name')->pluck('name', 'id') : collect();
        $dueStatuses = ['due' => 'Has balance', 'overdue' => 'Overdue', 'paid' => 'Fully paid'];
        // Enrollments with unpaid separate charges (all, or only those past their due date).
        $chargeDue = fn (string $kind) => \App\Models\EnrollmentCharge::with(['payments.reversal', 'refunds', 'installments'])->get()
            ->filter(fn ($charge) => ($kind === 'overdue' ? $charge->overdueMinor() : $charge->dueMinor()) > 0)->pluck('enrollment_id')->unique()->values()->all();
        $list = ListQuery::for(Enrollment::with(['student:id,name,email,role', 'batch:id,name,course_id', 'batch.course:id,name,level', 'feeInstallments.allocations.payment.reversal', 'charges.payments.reversal', 'charges.refunds', 'charges.installments'])
            ->when($student, fn ($query) => $query->where('student_id', $student->id))
            ->when($batch, fn ($query) => $query->where('batch_id', $batch->id)), $request)
            ->search(['student.name', 'student.email'])
            ->filter('batch_id', fn ($query, $id) => $query->where('batch_id', $id), $batches->keys()->all())
            ->filter('due', fn ($query, $due) => match ($due) {
                'overdue' => $query->where(fn ($query) => $query->whereHas('feeInstallments', fn ($row) => $row->outstanding()->whereDate('due_date', '<', today()))
                    ->orWhereIn('enrollments.id', $chargeDue('overdue'))),
                'due' => $query->where(fn ($query) => $query->whereHas('feeInstallments', fn ($row) => $row->outstanding())
                    ->orWhereIn('enrollments.id', $chargeDue('due'))),
                'paid' => $query->has('feeInstallments')->whereDoesntHave('feeInstallments', fn ($row) => $row->outstanding())
                    ->whereNotIn('enrollments.id', $chargeDue('due')),
            }, array_keys($dueStatuses))
            ->sorts(['admitted' => 'enrollment_date',
                'student' => fn ($query, $direction) => $query->orderBy(User::select('name')->whereColumn('users.id', 'enrollments.student_id'), $direction),
                'balance' => fn ($query, $direction) => $query->orderByRaw('(enrollments.total_fee - enrollments.discount_amount - enrollments.paid_amount + enrollments.refunded_amount'
                    .self::PACKAGE_BALANCE_SQL.') '.$direction)], '-admitted');
        if ($list->wantsCsv()) {
            return $list->csv('fee-ledger', ['Student ID' => fn ($row) => $row->student?->student_id, 'Student' => fn ($row) => $row->student?->name, 'Batch' => fn ($row) => $row->batch?->name,
                'Net agreed' => fn ($row) => Money::decimal($row->ledgerTotals()['net']),
                'Paid' => fn ($row) => Money::decimal($row->ledgerTotals()['paid']),
                'Outstanding' => fn ($row) => Money::decimal($row->ledgerTotals()['outstanding']),
                'Next due' => fn ($row) => $row->nextDueDate()?->format('Y-m-d')]);
        }
        $debt = app(OverviewService::class)->debtTotals($list->totalsQuery());
        $kpis = [['label' => 'Enrollments', 'value' => $list->counts()['total'], 'icon' => 'fa-user-graduate'],
            ['label' => 'Outstanding', 'value' => currency_format($debt['outstanding']), 'icon' => 'fa-wallet'],
            ['label' => 'Overdue', 'value' => currency_format($debt['overdue']), 'icon' => 'fa-triangle-exclamation']];
        if ($global) {
            $kpis[] = ['label' => 'Collected this month', 'value' => currency_format(app(OverviewService::class)->financialTotals()['This month net collected']),
                'icon' => 'fa-coins', 'note' => 'All enrollments, net of reversals'];
        }
        $filters = $global ? [['name' => 'batch_id', 'label' => 'Batch', 'options' => $batches], ['name' => 'due', 'label' => 'Balance', 'options' => $dueStatuses]]
            : [['name' => 'due', 'label' => 'Balance', 'options' => $dueStatuses]];
        $enrollments = $list->paginate();
        $payments = Payment::with(['enrollment.student:id,name,role', 'reversal', 'charge'])
            ->when($student, fn ($query) => $query->whereHas('enrollment', fn ($enrollment) => $enrollment->where('student_id', $student->id)))
            ->when($batch, fn ($query) => $query->whereHas('enrollment', fn ($enrollment) => $enrollment->where('batch_id', $batch->id)))
            ->orderByDesc('id')->paginate(20, ['*'], 'payments_page')->withQueryString();

        $refunds = FeeRefund::with('enrollment.student:id,name,role')
            ->when($student, fn ($query) => $query->whereHas('enrollment', fn ($enrollment) => $enrollment->where('student_id', $student->id)))
            ->when($batch, fn ($query) => $query->whereHas('enrollment', fn ($enrollment) => $enrollment->where('batch_id', $batch->id)))
            ->orderByDesc('id')->paginate(20, ['*'], 'refunds_page')->withQueryString();

        $reminders = can_route('whatsapp.index')
            ? WhatsappMessage::recentByEnrollment($enrollments->getCollection()->pluck('id')->all())
            : collect();

        return view('fees.ledger', compact('enrollments', 'payments', 'refunds', 'student', 'batch', 'kpis', 'filters', 'reminders'));
    }

    public function pay(Request $request, FeeInstallment $installment, PaymentService $service)
    {
        $data = $request->validate(['amount' => 'nullable|decimal:0,2|gt:0',
            'payment_method' => 'required|in:cash,bank,card,jazzcash,easypaisa,online',
            'transaction_reference' => 'nullable|string|max:255', 'submission_key' => 'required|string|min:16|max:64']);
        $payment = $service->pay($installment->enrollment_id, (string) ($data['amount'] ?? $installment->outstanding_amount),
            $data['payment_method'], $data['submission_key'], $request->user(), $data['transaction_reference'] ?? null, $installment->id);

        return redirect()->route('payments.show', $payment)->with('success', 'Payment recorded.');
    }

    public function reports(Request $request)
    {
        $data = $request->validate(['year' => 'nullable|integer|min:2000|max:2100', 'month' => 'nullable|integer|min:1|max:12',
            'batch_id' => 'nullable|integer', 'course_id' => 'nullable|integer', 'method' => 'nullable|in:'.implode(',', array_keys(self::METHODS))]);
        $period = Carbon::create((int) ($data['year'] ?? today()->year), (int) ($data['month'] ?? today()->month), 1);
        $start = $period->copy()->startOfMonth();
        $end = $period->copy()->endOfMonth();
        $scope = fn ($query) => $query
            ->when(! empty($data['batch_id']), fn ($query) => $query->where('batch_id', $data['batch_id']))
            ->when(! empty($data['course_id']), fn ($query) => $query->where(fn ($levelQuery) => $levelQuery->whereHas('batch', fn ($batch) => $batch->where('course_id', $data['course_id']))->orWhere(fn ($pendingQuery) => $pendingQuery->whereNull('batch_id')->where('course_id', $data['course_id']))));
        $paymentQuery = Payment::whereBetween('paid_at', [$start, $end])->whereHas('enrollment', $scope)
            ->when(! empty($data['method']), fn ($query) => $query->where('method', $data['method']));
        $reversalQuery = PaymentReversal::whereBetween('payment_reversals.created_at', [$start, $end])->whereHas('payment.enrollment', $scope)
            ->when(! empty($data['method']), fn ($query) => $query->whereHas('payment', fn ($payment) => $payment->where('method', $data['method'])));
        $refundQuery = FeeRefund::whereBetween('refunded_at', [$start, $end])->whereHas('enrollment', $scope)
            ->when(! empty($data['method']), fn ($query) => $query->where('method', $data['method']));
        if ($request->query('export') === 'csv') {
            $rows = (function () use ($paymentQuery, $reversalQuery, $refundQuery) {
                foreach ((clone $paymentQuery)->with(['enrollment.student:id,name,role', 'charge'])->orderBy('paid_at')->lazy(500) as $payment) {
                    yield [$payment->paid_at?->format('Y-m-d H:i'), 'Payment', $payment->receipt_number, $payment->enrollment->student->name, $payment->enrollment->student->student_id, $payment->method, $payment->purpose, $payment->amount];
                }
                foreach ((clone $reversalQuery)->with(['payment.enrollment.student:id,name,role', 'payment.charge'])->orderBy('payment_reversals.id')->lazy(500) as $reversal) {
                    yield [$reversal->created_at ? Carbon::parse($reversal->created_at)->format('Y-m-d H:i') : '', 'Reversal', $reversal->payment->receipt_number, $reversal->payment->enrollment->student->name, $reversal->payment->enrollment->student->student_id,
                        $reversal->payment->method, $reversal->payment->purpose, '-'.$reversal->payment->amount];
                }
                foreach ((clone $refundQuery)->with(['enrollment.student:id,name,role', 'charge'])->orderBy('refunded_at')->lazy(500) as $refund) {
                    yield [$refund->refunded_at?->format('Y-m-d H:i'), 'Refund', $refund->voucher_number, $refund->enrollment->student->name, $refund->enrollment->student->student_id, $refund->method, $refund->charge?->label ?? 'Level fee', '-'.$refund->amount];
                }
            })();

            return ListQuery::download('fee-collections', ['Date', 'Entry', 'Receipt', 'Student', 'Student ID', 'Method', 'Fee type', 'Amount'], $rows);
        }
        $paid = Money::minor((string) (clone $paymentQuery)->sum('amount'));
        $reversed = Money::minor((string) (clone $reversalQuery)->join('payments', 'payments.id', '=', 'payment_reversals.payment_id')->sum('payments.amount'));
        $refunded = Money::minor((string) (clone $refundQuery)->sum('amount'));
        $netMinor = $paid - $reversed - $refunded;
        // Net collected per separate charge type; the level fee is the remainder after refunds.
        $chargeNet = fn (string $type) => Money::minor((string) (clone $paymentQuery)->whereHas('charge', fn ($charge) => $charge->where('type', $type))->sum('amount'))
            - Money::minor((string) (clone $reversalQuery)->whereHas('payment.charge', fn ($charge) => $charge->where('type', $type))
                ->join('payments', 'payments.id', '=', 'payment_reversals.payment_id')->sum('payments.amount'))
            - Money::minor((string) (clone $refundQuery)->whereHas('charge', fn ($charge) => $charge->where('type', $type))->sum('amount'));
        $admissionNet = $chargeNet('admission');
        $transferNet = $chargeNet('transfer');
        $planNet = $chargeNet('plan');
        $levelNet = $netMinor - $admissionNet - $transferNet - $planNet;
        $formatNet = fn (int $amount) => ($amount < 0 ? '-' : '').currency_format(Money::decimal(abs($amount)));
        $net = ($netMinor < 0 ? '-' : '').Money::decimal(abs($netMinor));
        $kpis = [['label' => 'Payments', 'value' => currency_format(Money::decimal($paid)), 'icon' => 'fa-arrow-down', 'note' => (clone $paymentQuery)->count().' receipts'],
            ['label' => 'Reversals', 'value' => currency_format(Money::decimal($reversed)), 'icon' => 'fa-rotate-left', 'note' => (clone $reversalQuery)->count().' reversed'],
            ['label' => 'Refunds', 'value' => currency_format(Money::decimal($refunded)), 'icon' => 'fa-hand-holding-dollar', 'note' => (clone $refundQuery)->count().' refunded'],
            ['label' => 'Admission fees', 'value' => $formatNet($admissionNet), 'icon' => 'fa-user-plus', 'note' => 'Net of reversals'],
            ['label' => 'Transfer charges', 'value' => $formatNet($transferNet), 'icon' => 'fa-right-left', 'note' => 'Net of reversals'],
            ['label' => 'Multi-level packages', 'value' => $formatNet($planNet), 'icon' => 'fa-layer-group', 'note' => 'Upfront plan payments, net of reversals and refunds'],
            ['label' => 'Level fees', 'value' => $formatNet($levelNet), 'icon' => 'fa-graduation-cap', 'note' => 'Net of reversals and refunds'],
            ['label' => 'Net collected', 'value' => currency_format($net), 'icon' => 'fa-coins', 'note' => $start->format('d M Y').' – '.$end->format('d M Y')]];
        $payments = $paymentQuery->with(['enrollment.student:id,name,role', 'reversal', 'charge'])->orderBy('paid_at')->paginate(50)->withQueryString();
        $reversals = $reversalQuery->with(['payment.enrollment.student:id,name,role', 'payment.charge'])->orderBy('payment_reversals.id')->paginate(50, ['*'], 'reversals_page')->withQueryString();
        $refunds = $refundQuery->with('enrollment.student:id,name,role')->orderBy('refunded_at')->paginate(50, ['*'], 'refunds_page')->withQueryString();
        $filters = [['name' => 'year', 'label' => 'Year', 'options' => self::collectionYears()],
            ['name' => 'month', 'label' => 'Month', 'options' => self::MONTHS],
            ['name' => 'batch_id', 'label' => 'Batch', 'options' => Batch::orderBy('name')->pluck('name', 'id')],
            ['name' => 'course_id', 'label' => 'Course', 'options' => Course::orderBy('name')->pluck('name', 'id')],
            ['name' => 'method', 'label' => 'Method', 'options' => self::METHODS]];

        return view('fees.report', compact('payments', 'reversals', 'refunds', 'net', 'start', 'end', 'kpis', 'filters'));
    }

    public const METHODS = ['cash' => 'Cash', 'bank' => 'Bank', 'card' => 'Card', 'jazzcash' => 'JazzCash', 'easypaisa' => 'Easypaisa', 'online' => 'Online'];

    public const MONTHS = [1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April', 5 => 'May', 6 => 'June',
        7 => 'July', 8 => 'August', 9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December'];

    /** Year options for the collection report: from the first recorded payment to this year, newest first. */
    private static function collectionYears(): array
    {
        $first = Payment::min('paid_at');
        $startYear = $first ? (int) Carbon::parse($first)->year : (int) today()->year;
        $endYear = (int) today()->year;
        $years = range($endYear, min($startYear, $endYear));

        return array_combine($years, $years);
    }

    /** Shared date/batch/course filters for the Admin reports. */
    public static function reportFilters(): array
    {
        return [['name' => 'start_date', 'label' => 'From', 'type' => 'date'], ['name' => 'end_date', 'label' => 'To', 'type' => 'date'],
            ['name' => 'batch_id', 'label' => 'Batch', 'options' => Batch::orderBy('name')->pluck('name', 'id')],
            ['name' => 'course_id', 'label' => 'Course', 'options' => Course::orderBy('name')->pluck('name', 'id')]];
    }
}
