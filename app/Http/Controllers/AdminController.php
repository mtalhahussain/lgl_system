<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Course;
use App\Models\Batch;
use App\Models\FeeInstallment;
use App\Models\Enrollment;
use Illuminate\Http\Request;

class AdminController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware('role:admin')->except('staffDashboard');
    }

    public function dashboard()
    {
        $stats = ['Active students' => User::students()->where('is_active', true)->whereHas('enrollments', fn ($query) => $query->where('status', 'active'))->count(),
            'Teachers' => User::teachers()->where('is_active', true)->count(), 'Ongoing batches' => Batch::where('status', 'ongoing')->count()];
        $finance = \Illuminate\Support\Facades\Schema::hasTable('payments') ? app(\App\Services\OverviewService::class)->financialTotals() : null;
        $profitLoss = \Illuminate\Support\Facades\Schema::hasTable('expenses') ? app(\App\Services\ProfitLossService::class)->total(now()) : null;
        $recent = Enrollment::with(['student:id,name,role', 'batch:id,name'])->orderByDesc('id')->limit(10)->get();
        $context = app(\App\Support\BranchContext::class);
        $branchDays = null;
        $branchSummary = null;
        if ($context->id()) {
            $teacherFreeSlotDays = \App\Models\Setting::teacherFreeSlotDays($context->id());
        } else {
            // All branches: each branch's batches use that branch's own slot days; plus a per-branch summary.
            $branches = \App\Models\Branch::orderBy('name')->get(['id', 'name', 'code', 'is_active']);
            $branchDays = $branches->mapWithKeys(fn ($branch) => [$branch->id => \App\Models\Setting::teacherFreeSlotDays($branch->id)])->all();
            $teacherFreeSlotDays = $branchDays ? max($branchDays) : \App\Models\Setting::teacherFreeSlotDays();
            $branchSummary = $this->branchSummary($branches);
        }
        $endingSoon = app(\App\Services\TeacherScheduleService::class)->batchesEndingSoon($teacherFreeSlotDays, $branchDays);
        $branchNames = $branchDays ? \App\Models\Branch::whereIn('id', array_keys($branchDays))->orderBy('name')->get(['id', 'code']) : collect();

        return view('dashboards.admin', compact('stats', 'finance', 'profitLoss', 'recent', 'endingSoon', 'teacherFreeSlotDays', 'branchDays', 'branchNames', 'branchSummary'));
    }

    /** Active students, teachers (by home branch), ongoing batches and leads per branch, for the All branches dashboard. */
    private function branchSummary($branches): array
    {
        $students = User::students()->where('is_active', true)->whereHas('enrollments', fn ($query) => $query->where('status', 'active'))
            ->selectRaw('branch_id, COUNT(*) AS total')->groupBy('branch_id')->pluck('total', 'branch_id');
        $teachers = User::teachers()->where('is_active', true)->selectRaw('branch_id, COUNT(*) AS total')->groupBy('branch_id')->pluck('total', 'branch_id');
        $batches = Batch::where('status', 'ongoing')->selectRaw('branch_id, COUNT(*) AS total')->groupBy('branch_id')->pluck('total', 'branch_id');
        $outstanding = FeeInstallment::outstanding()->join('enrollments', 'enrollments.id', '=', 'fee_installments.enrollment_id')
            ->whereIn('enrollments.status', ['active', 'completed'])
            ->selectRaw('enrollments.branch_id, COUNT(DISTINCT enrollments.student_id) AS total')->groupBy('enrollments.branch_id')->pluck('total', 'branch_id');

        return $branches->map(fn ($branch) => ['branch' => $branch, 'students' => (int) ($students[$branch->id] ?? 0),
            'teachers' => (int) ($teachers[$branch->id] ?? 0), 'batches' => (int) ($batches[$branch->id] ?? 0),
            'owing' => (int) ($outstanding[$branch->id] ?? 0)])->all();
    }

    /** Staff home: shortcuts to the modules Admin granted to Staff (no finance totals). */
    public function staffDashboard(Request $request)
    {
        $user = $request->user();
        $modules = collect(\App\Models\RolePermission::modulesFor('staff'))
            ->map(fn ($meta, $module) => $meta + ['granted' => collect(array_keys(\App\Models\RolePermission::actionsFor('staff', $module)))
                ->filter(fn ($action) => \App\Models\RolePermission::allows($user, $module, $action))->values()->all()])
            ->filter(fn ($meta) => $meta['granted'] !== []);

        return view('dashboards.staff', compact('modules'));
    }
}
