<?php

namespace App\Models\Concerns;

use App\Exceptions\BranchSelectionRequired;
use App\Models\Branch;
use App\Models\Scopes\BranchScope;
use App\Support\BranchContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Records owned by one branch. The branch is fixed when the record is created:
 * taken from the trusted linked record (inheritedBranchId), else the web
 * user's branch context (refused in All branches mode), else the default
 * branch. Later edits never move historical ownership. Admin (specific branch)
 * and Staff only see and create records of their working branch.
 */
trait BelongsToBranch
{
    protected static function bootBelongsToBranch(): void
    {
        static::addGlobalScope(new BranchScope);
        static::creating(function ($model) {
            $context = app(BranchContext::class);
            // All branches is view-only: nothing branch-owned is created there, even with a linked record.
            if ($context->isAll()) {
                throw new BranchSelectionRequired;
            }
            $model->branch_id ??= $model->inheritedBranchId()
                ?? $context->branchForNewRecord()
                ?? Branch::defaultId();
            $working = $context->scopeId();
            abort_if($working !== null && (int) $model->branch_id !== $working, 403,
                'This record belongs to another branch. Switch to that branch to work on it.');
        });
        static::updating(function ($model) {
            if ($model->isDirty('branch_id') && $model->getOriginal('branch_id') !== null) {
                throw new \LogicException(class_basename($model).' branch ownership cannot change.');
            }
        });
    }

    /** Override to derive the branch from a linked record. */
    protected function inheritedBranchId(): ?int
    {
        return null;
    }

    /** Branch of a linked record, read without the working-branch filter (trusted data only). */
    protected static function branchOf(string $class, $id): ?int
    {
        return $id ? $class::withoutGlobalScope(BranchScope::class)->whereKey($id)->value('branch_id') : null;
    }

    public function applyBranchScope(Builder $builder, int $branchId): void
    {
        $builder->where($this->qualifyColumn('branch_id'), $branchId);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
