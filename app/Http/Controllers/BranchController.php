<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Branch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Admin-only branch management (U170). Not grantable to Staff. */
class BranchController extends Controller
{
    public function index()
    {
        $branches = Branch::query()
            ->withCount([
                // Branch management shows every branch, not only the working one.
                'teachers' => fn ($q) => $q->withoutGlobalScope(\App\Models\Scopes\BranchScope::class),
                'courseFees',
            ])
            ->orderByDesc('is_active')->orderBy('name')->get();
        $counts = [];
        foreach (['students' => ['users', 'student'], 'staff' => ['users', 'staff'], 'batches' => ['batches', null]] as $key => [$table, $role]) {
            $counts[$key] = DB::table($table)->when($role, fn ($q) => $q->where('role', $role))
                ->whereNotNull('branch_id')->selectRaw('branch_id, count(*) as total')->groupBy('branch_id')->pluck('total', 'branch_id');
        }

        return view('admin.branches.index', compact('branches', 'counts'));
    }

    public function create()
    {
        return view('admin.branches.form', ['branch' => null]);
    }

    public function store(Request $request)
    {
        $branch = DB::transaction(function () use ($request) {
            $branch = Branch::create($this->validated($request));
            $this->audit($request, 'branch.created', $branch, null, $branch->only($branch->getFillable()));

            return $branch;
        });

        return redirect()->route('branches.index')->with('success', "Branch {$branch->name} created.");
    }

    public function edit(Branch $branch)
    {
        return view('admin.branches.form', compact('branch'));
    }

    public function update(Request $request, Branch $branch)
    {
        $data = $this->validated($request, $branch);
        DB::transaction(function () use ($request, $branch, $data) {
            $branch = Branch::lockForUpdate()->findOrFail($branch->id);
            $before = $branch->only(array_keys($data));
            $branch->update($data);
            if ($changes = $branch->getChanges()) {
                $this->audit($request, 'branch.updated', $branch, array_intersect_key($before, $changes), array_intersect_key($data, $changes));
            }
        });

        return redirect()->route('branches.index')->with('success', 'Branch updated.');
    }

    public function toggle(Request $request, Branch $branch)
    {
        DB::transaction(function () use ($request, $branch) {
            $branch = Branch::lockForUpdate()->findOrFail($branch->id);
            if ($branch->is_active && Branch::active()->lockForUpdate()->count() <= 1) {
                throw ValidationException::withMessages(['branch' => 'At least one branch must stay active.']);
            }
            $branch->update(['is_active' => ! $branch->is_active]);
            $this->audit($request, $branch->is_active ? 'branch.activated' : 'branch.deactivated', $branch,
                ['is_active' => ! $branch->is_active], ['is_active' => $branch->is_active]);
        });

        return back()->with('success', $branch->fresh()->is_active ? 'Branch activated.' : 'Branch deactivated. Its records are kept.');
    }

    public function destroy(Request $request, Branch $branch)
    {
        DB::transaction(function () use ($request, $branch) {
            $branch = Branch::lockForUpdate()->findOrFail($branch->id);
            if ($branch->hasHistory()) {
                throw ValidationException::withMessages(['branch' => 'This branch has records. Deactivate it instead of deleting.']);
            }
            if ($branch->is_active && Branch::active()->count() <= 1) {
                throw ValidationException::withMessages(['branch' => 'At least one branch must stay active.']);
            }
            $this->audit($request, 'branch.deleted', $branch, $branch->only($branch->getFillable()), null);
            $branch->delete();
        });

        return redirect()->route('branches.index')->with('success', 'Branch deleted.');
    }

    private function validated(Request $request, ?Branch $branch = null): array
    {
        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);

        return $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('branches', 'name')->ignore($branch?->id)],
            'code' => ['required', 'regex:/^[A-Z0-9]{2,10}$/', Rule::unique('branches', 'code')->ignore($branch?->id)],
            'address' => ['nullable', 'string', 'max:500'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^\+?[0-9 -]+$/'],
            'email' => ['nullable', 'email', 'max:255'],
        ], ['code.regex' => 'Use 2–10 letters or digits, e.g. ISB. It prefixes new receipt numbers.']);
    }

    private function audit(Request $request, string $action, Branch $branch, ?array $before, ?array $after): void
    {
        AuditLog::create(['actor_id' => $request->user()->id, 'action' => $action, 'subject_type' => 'branch',
            'subject_id' => $branch->id, 'changes' => ['before' => $before, 'after' => $after]]);
    }
}
