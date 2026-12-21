<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

/**
 * One branch expense. Final once recorded: only the void fields may be set later (with a reason),
 * and records are never deleted, so the history and the profit & loss stay reproducible.
 */
class Expense extends Model
{
    use BelongsToBranch;

    public const METHODS = ['cash' => 'Cash', 'bank' => 'Bank', 'cheque' => 'Cheque', 'card' => 'Card', 'jazzcash' => 'JazzCash', 'easypaisa' => 'Easypaisa'];

    private const VOID_FIELDS = ['voided_at', 'voided_by', 'void_reason', 'updated_at'];

    protected $fillable = ['expense_category_id', 'spent_on', 'amount', 'method', 'paid_to', 'reference', 'note', 'recorded_by'];

    protected function casts(): array
    {
        return ['spent_on' => 'date', 'amount' => 'decimal:2', 'voided_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $expense) {
            if ($expense->getOriginal('voided_at') !== null || array_diff(array_keys($expense->getDirty()), self::VOID_FIELDS)) {
                throw new \LogicException('Expenses are final. Void it and record a new one.');
            }
        });
        static::deleting(fn () => throw new \LogicException('Expenses cannot be deleted. Void it instead.'));
    }

    public function category()
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    public function recorder()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function voider()
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function scopeActive($query)
    {
        return $query->whereNull('voided_at');
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    public function methodLabel(): string
    {
        return self::METHODS[$this->method] ?? $this->method;
    }
}
