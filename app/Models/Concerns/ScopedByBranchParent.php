<?php

namespace App\Models\Concerns;

use App\Exceptions\BranchSelectionRequired;
use App\Models\Scopes\BranchScope;
use App\Support\BranchContext;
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

    /** Override when the parent link is nullable and unlinked rows are shared by all branches. */
    protected function branchParentIsOptional(): bool
    {
        return false;
    }

    protected static function bootScopedByBranchParent(): void
    {
        static::addGlobalScope(new BranchScope);
        static::creating(function ($model) {
            $context = app(BranchContext::class);
            if ($context->isAll()) {
                throw new BranchSelectionRequired;
            }
            [$column, $parent] = $model->branchParent();
            // The parent must be visible in the working branch (the parent query carries the branch scope).
            abort_if($context->scopeId() !== null && $model->{$column} && ! $parent::whereKey($model->{$column})->exists(), 403,
                'This record belongs to another branch. Switch to that branch to work on it.');
        });
    }

    public function applyBranchScope(Builder $builder, int $branchId): void
    {
        [$column, $parent] = $this->branchParent();
        $model = new $parent;
        $parents = $parent::query()->select($model->qualifyColumn($model->getKeyName()));
        if ($this->branchParentIsOptional()) {
            // Records without a parent (for example a manual certificate) are institute-wide.
            $builder->where(fn ($query) => $query->whereIn($this->qualifyColumn($column), $parents)->orWhereNull($this->qualifyColumn($column)));
        } else {
            $builder->whereIn($this->qualifyColumn($column), $parents);
        }
    }
}
