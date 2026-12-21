<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Services\ProfitLossService;
use App\Support\ListQuery;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Admin: monthly profit & loss, per branch (All branches) or for the working branch. */
class ProfitLossController extends Controller
{
    public function show(Request $request, ProfitLossService $profitLoss)
    {
        $current = now()->startOfMonth();
        $value = (string) $request->query('month', '');
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $value) ? Carbon::createFromFormat('Y-m-d', $value.'-01')->startOfMonth() : $current;
        if ($month->gt($current) || $month->lt($current->copy()->subYears(10))) {
            $month = $current;
        }
        $rows = $profitLoss->byBranch($month);
        $branches = Branch::whereIn('id', array_keys($rows))->orderBy('name')->get(['id', 'name', 'code'])->keyBy('id');
        $total = $profitLoss->total($month);
        $previous = $profitLoss->total($month->copy()->subMonthNoOverflow());
        $categories = $profitLoss->expensesByCategory($month);

        if ($request->query('export') === 'csv') {
            $lines = [];
            foreach ($branches as $id => $branch) {
                $lines[] = [$branch->name, ...array_map(fn ($line) => self::plain($rows[$id][$line]), ['fees', 'refunds', 'salaries', 'expenses', 'net'])];
            }
            $lines[] = ['Total', ...array_map(fn ($line) => self::plain($total[$line]), ['fees', 'refunds', 'salaries', 'expenses', 'net'])];

            return ListQuery::download('profit-loss-'.$month->format('Y-m'), ['Branch', 'Fees collected', 'Refunds', 'Salaries paid', 'Expenses', 'Net'], $lines);
        }

        return view('reports.profit-loss', ['month' => $month, 'isCurrent' => $month->equalTo($current), 'rows' => $rows, 'branches' => $branches,
            'total' => $total, 'previous' => $previous, 'categories' => $categories, 'lines' => ProfitLossService::LINES]);
    }

    private static function plain(int $minor): string
    {
        return ($minor < 0 ? '-' : '').Money::decimal(abs($minor));
    }
}
