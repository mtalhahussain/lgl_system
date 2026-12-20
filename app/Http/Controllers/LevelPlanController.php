<?php

namespace App\Http\Controllers;

use App\Models\Batch;
use App\Models\LevelPlan;
use App\Services\EnrollmentService;
use App\Services\LevelPlanService;
use App\Services\PaymentService;
use App\Support\EnrollmentLink;
use Illuminate\Http\Request;

class LevelPlanController extends Controller
{
    public const FILTERS = ['due' => 'Next level due', 'withdrawn' => 'Withdrawn', 'active' => 'All active', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];

    public function index(Request $request)
    {
        $status = array_key_exists($request->query('status'), self::FILTERS) ? $request->query('status') : 'due';
        $plans = LevelPlan::with(['student:id,name,role', 'enrollments.batch.course'])
            ->where('status', in_array($status, ['due', 'withdrawn'], true) ? 'active' : $status)
            ->when($request->filled('student'), fn ($query) => $query->where('student_id', (int) $request->query('student')))
            ->orderByDesc('id')->get()
            ->when($status === 'due', fn ($rows) => $rows->filter->isNextDue()->values())
            ->when($status === 'withdrawn', fn ($rows) => $rows->filter->withdrawnAdmission()->values());
        $levels = $plans->filter->isNextDue()->map->nextLevel()->unique()->values();
        $batches = Batch::with(['course', 'teacher:id,name'])->whereIn('status', ['upcoming', 'ongoing'])
            ->whereHas('course', fn ($query) => $query->where('is_active', true)->whereIn('level', $levels))
            ->orderBy('start_date')->get()->filter->hasCapacity()
            ->groupBy(fn ($batch) => $batch->course->level);
        $active = LevelPlan::with('enrollments.batch.course')->where('status', 'active')->get();
        $counts = ['due' => $active->filter->isNextDue()->count(), 'withdrawn' => $active->filter->withdrawnAdmission()->count()];

        return view('level-plans.index', compact('plans', 'batches', 'status', 'counts'));
    }

    public function prepare(Request $request, LevelPlan $plan, LevelPlanService $service)
    {
        if (is_array($request->input('schedule'))) {
            $request->merge(['schedule' => array_values(array_filter($request->input('schedule'), fn ($row) => ! is_array($row) || filled($row['amount'] ?? null) || filled($row['due_date'] ?? null)))]);
        }
        $data = $request->validate(['schedule' => 'nullable|array|min:2|max:12',
            'schedule.*.amount' => 'required|decimal:0,2|min:0|max:99999999.99', 'schedule.*.due_date' => 'required|date_format:Y-m-d']);
        $enrollment = $service->prepareBeforeBatch($plan, $data['schedule'] ?? null);

        return redirect(EnrollmentLink::detail($enrollment))->with('success', 'Fee agreement created. Record payments now and assign the batch later.');
    }

    public function next(Request $request, LevelPlan $plan, LevelPlanService $service)
    {
        if (is_array($request->input('schedule'))) {
            $request->merge(['schedule' => array_values(array_filter($request->input('schedule'), fn ($row) => ! is_array($row) || filled($row['amount'] ?? null) || filled($row['due_date'] ?? null)))]);
        }
        $data = $request->validate(['batch_id' => 'required|integer|exists:batches,id', 'installments' => 'nullable|integer|min:1|max:12',
            'schedule' => 'nullable|array|min:2|max:12', 'schedule.*.amount' => 'required|decimal:0,2|min:0|max:99999999.99',
            'schedule.*.due_date' => 'required|date_format:Y-m-d']);
        $enrollment = $service->admitNext($plan, (int) $data['batch_id'], (int) ($data['installments'] ?? 1), $data['schedule'] ?? null);
        app(EnrollmentService::class)->notifyEnrollment($enrollment);

        return redirect(EnrollmentLink::detail($enrollment))->with('success', 'Next level admitted at the plan price.');
    }

    public function cancel(Request $request, LevelPlan $plan, LevelPlanService $service)
    {
        $data = $request->validate(['cancel_reason' => 'required|string|min:5|max:500',
            'refund_amount' => 'nullable|decimal:0,2|min:0|max:99999999.99',
            'refund_method' => 'nullable|in:'.implode(',', array_keys(PaymentService::REFUND_METHODS)),
            'submission_key' => 'nullable|string|min:16|max:64']);
        $service->cancel($plan, $data['cancel_reason'], ['amount' => $data['refund_amount'] ?? '0',
            'method' => $data['refund_method'] ?? null, 'submission_key' => $data['submission_key'] ?? null]);

        return back()->with('success', 'Multi-level plan cancelled. Existing admissions and payments are unchanged.');
    }
}
