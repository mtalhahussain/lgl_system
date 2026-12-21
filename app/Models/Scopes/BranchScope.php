<?php

namespace App\Models\Scopes;

use App\Support\BranchContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Limits queries to the working branch of a signed-in Admin (specific branch)
 * or Staff member. Teachers and Students keep their own record scopes, and
 * CLI, queue and webhook code is never limited by a browser session.
 */
class BranchScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $branchId = app(BranchContext::class)->scopeId();
        if ($branchId !== null) {
            $model->applyBranchScope($builder, $branchId);
        }
    }
}
