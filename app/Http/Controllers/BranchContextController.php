<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Support\BranchContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Admin's top-bar branch switcher. The choice lives in this admin's session only. */
class BranchContextController extends Controller
{
    public function switch(Request $request, BranchContext $context)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $data = $request->validate([
            'branch' => ['required', 'string', Rule::in(array_merge([BranchContext::ALL],
                Branch::active()->pluck('id')->map(fn ($id) => (string) $id)->all()))],
        ], ['branch.in' => 'That branch is not active.']);

        $from = $context->label();
        $request->session()->put(BranchContext::SESSION_KEY, $data['branch'] === BranchContext::ALL ? BranchContext::ALL : (int) $data['branch']);
        $context->resolve($request->user(), $request->session());

        AuditLog::create(['actor_id' => $request->user()->id, 'action' => 'branch.context_switched', 'subject_type' => 'branch',
            'subject_id' => $context->id(), 'changes' => ['before' => $from, 'after' => $context->label()]]);

        return redirect()->back()->with('success', 'Now working in '.$context->label().'.');
    }
}
