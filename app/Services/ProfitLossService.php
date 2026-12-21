<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\FeeRefund;
use App\Models\Payment;
use App\Models\TeacherPayout;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * Monthly profit & loss per branch: fees collected (posted payments) minus refunds, salaries paid
 * (posted payouts) and expenses (not voided). Queries follow the branch scope, so a specific branch
 * sees only itself and All branches sees every branch. Amounts are minor units internally.
 */
class ProfitLossService
{
    public const LINES = ['fees' => 'Fees collected', 'refunds' => 'Refunds', 'salaries' => 'Salaries paid', 'expenses' => 'Expenses'];

    /** @return array<int, array{fees: int, refunds: int, salaries: int, expenses: int, net: int}> keyed by branch id */
    public function byBranch(Carbon $month): array
    {
        [$start, $end] = [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()];
        $sum = fn ($query) => $query->selectRaw('branch_id, SUM(amount) AS total')->groupBy('branch_id')->pluck('total', 'branch_id');
        $lines = [
            'fees' => $sum(Payment::posted()->whereBetween('paid_at', [$start, $end])),
            'refunds' => $sum(FeeRefund::whereBetween('refunded_at', [$start, $end])),
            'salaries' => $sum(TeacherPayout::posted()->whereBetween('paid_at', [$start, $end])),
            'expenses' => $sum(Expense::active()->whereDate('spent_on', '>=', $start->toDateString())->whereDate('spent_on', '<=', $end->toDateString())),
        ];
        $branches = collect($lines)->flatMap(fn ($totals) => $totals->keys())->unique()->filter();
        $rows = [];
        foreach ($branches as $branchId) {
            $row = [];
            foreach ($lines as $line => $totals) {
                $row[$line] = self::minor($totals[$branchId] ?? 0);
            }
            $row['net'] = $row['fees'] - $row['refunds'] - $row['salaries'] - $row['expenses'];
            $rows[(int) $branchId] = $row;
        }

        return $rows;
    }

    /** Totals of all visible branches. @return array{fees: int, refunds: int, salaries: int, expenses: int, net: int} */
    public function total(Carbon $month): array
    {
        $total = ['fees' => 0, 'refunds' => 0, 'salaries' => 0, 'expenses' => 0, 'net' => 0];
        foreach ($this->byBranch($month) as $row) {
            foreach ($row as $line => $amount) {
                $total[$line] += $amount;
            }
        }

        return $total;
    }

    /** Expenses per category for the month (visible branches). @return array<string, int> */
    public function expensesByCategory(Carbon $month): array
    {
        return Expense::active()->whereDate('expenses.spent_on', '>=', $month->copy()->startOfMonth()->toDateString())
            ->whereDate('expenses.spent_on', '<=', $month->copy()->endOfMonth()->toDateString())
            ->join('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id')
            ->selectRaw('expense_categories.name AS category, SUM(expenses.amount) AS total')->groupBy('expense_categories.name')
            ->orderByDesc('total')->pluck('total', 'category')->map(fn ($total) => self::minor($total))->all();
    }

    /** Database SUM (string, int or float) to minor units, rounded to cents. */
    private static function minor(mixed $total): int
    {
        return Money::minor(number_format((float) $total, 2, '.', ''));
    }

    public static function format(int $minor): string
    {
        return ($minor < 0 ? '-' : '').currency_format(Money::decimal(abs($minor)));
    }
}
