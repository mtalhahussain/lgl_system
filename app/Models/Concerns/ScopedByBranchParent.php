<?php

namespace App\Models\Concerns;

use App\Models\Scopes\BranchScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Records without their own branch column that follow a branch-owned parent
 * (a class session follows its batch, an installment its admission). Their
 * queries are limited to parents visible in the working branch.
 */
trait ScopedByBranchParent
{
    /** @return array{0: string, 1: class-string} foreign key column and parent model */
    abstract protected function branchParent(): array;

    protected static function bootScopedByBranchParent(): void
    {
        static::addGlobalScope(new BranchScope);
    }

    public function applyBranchScope(Builder $builder, int $branchId): void
    {
        [$column, $parent] = $this->branchParent();
        $model = new $parent;
        $builder->whereIn($this->qualifyColumn($column), $parent::query()->select($model->qualifyColumn($model->getKeyName())));
    }
}
