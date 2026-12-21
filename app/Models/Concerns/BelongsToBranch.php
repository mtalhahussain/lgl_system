<?php

namespace App\Models\Concerns;

use App\Models\Branch;
use App\Support\BranchContext;

/**
 * Records owned by one branch. The branch is fixed when the record is created:
 * taken from the trusted linked record (inheritedBranchId), else the web
 * user's branch context (refused in All branches mode), else the default
 * branch. Later edits never move historical ownership.
 */
trait BelongsToBranch
{
    protected static function bootBelongsToBranch(): void
    {
        static::creating(function ($model) {
            $model->branch_id ??= $model->inheritedBranchId()
                ?? app(BranchContext::class)->branchForNewRecord()
                ?? Branch::defaultId();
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

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
