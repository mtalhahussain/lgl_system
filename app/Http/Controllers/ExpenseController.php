<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Support\ListQuery;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Branch expenses: record (final), list with filters/CSV, void with a reason; institute-wide categories. */
class ExpenseController extends Controller
{
    public function index(Request $request)
    {
        $list = ListQuery::for(Expense::with(['category:id,name', 'recorder:id,name', 'voider:id,name', 'branch:id,code']), $request)
            ->search(['paid_to', 'reference', 'note'])
            ->filter('category', fn ($query, $id) => $query->where('expense_category_id', (int) $id), ExpenseCategory::pluck('id')->all())
            ->filter('method', fn ($query, $method) => $query->where('method', $method), array_keys(Expense::METHODS))
            ->filter('status', fn ($query, $status) => $status === 'voided' ? $query->whereNotNull('voided_at') : $query->whereNull('voided_at'), ['active', 'voided'])
            ->dateRange('spent_on')
            ->sorts(['date' => fn ($query, $dir) => $query->orderBy('spent_on', $dir)->orderBy('id', $dir), 'amount' => 'amount'], '-date');
        if ($list->wantsCsv()) {
            return $list->csv('expenses', ['Date' => fn ($row) => $row->spent_on->toDateString(), 'Branch' => fn ($row) => $row->branch?->code,
                'Category' => fn ($row) => $row->category?->name, 'Amount' => fn ($row) => $row->amount, 'Method' => fn ($row) => $row->methodLabel(),
                'Paid to' => fn ($row) => $row->paid_to, 'Reference' => fn ($row) => $row->reference, 'Note' => fn ($row) => $row->note,
                'Recorded by' => fn ($row) => $row->recorder?->name, 'Status' => fn ($row) => $row->isVoided() ? 'Voided' : 'Active',
                'Void reason' => fn ($row) => $row->void_reason]);
        }
        $matched = Money::minor(number_format((float) (clone $list->totalsQuery())->whereNull('voided_at')->sum('amount'), 2, '.', ''));
        $month = Money::minor(number_format((float) Expense::active()->whereDate('spent_on', '>=', today()->startOfMonth()->toDateString())->whereDate('spent_on', '<=', today()->toDateString())->sum('amount'), 2, '.', ''));
        $counts = $list->counts(['voided' => 'expenses.voided_at IS NOT NULL']);
        $kpis = [['label' => 'This month', 'value' => currency_format(Money::decimal($month)), 'icon' => 'fa-calendar', 'note' => 'Active expenses, '.today()->format('F')],
            ['label' => 'Shown total', 'value' => currency_format(Money::decimal($matched)), 'icon' => 'fa-receipt', 'note' => 'Matching filters, voided excluded'],
            ['label' => 'Entries', 'value' => $counts['total'] - $counts['voided'], 'icon' => 'fa-list'],
            ['label' => 'Voided', 'value' => $counts['voided'], 'icon' => 'fa-ban']];
        $filters = [['name' => 'category', 'label' => 'Category', 'options' => ExpenseCategory::orderBy('name')->pluck('name', 'id')->all()],
            ['name' => 'method', 'label' => 'Method', 'options' => Expense::METHODS],
            ['name' => 'status', 'label' => 'Status', 'options' => ['active' => 'Active', 'voided' => 'Voided']],
            ['name' => 'from', 'label' => 'From', 'type' => 'date'], ['name' => 'to', 'label' => 'To', 'type' => 'date']];

        return view('expenses.index', ['expenses' => $list->paginate(), 'kpis' => $kpis, 'filters' => $filters]);
    }

    public function create()
    {
        return view('expenses.form', ['categories' => ExpenseCategory::active()->orderBy('name')->get(['id', 'name']), 'methods' => Expense::METHODS]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'expense_category_id' => ['required', 'integer', Rule::exists('expense_categories', 'id')->where('is_active', true)],
            'spent_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:today'],
            'amount' => ['required', 'regex:/^\d{1,10}(\.\d{1,2})?$/D', 'not_regex:/^0+(\.0+)?$/D'],
            'method' => ['required', Rule::in(array_keys(Expense::METHODS))],
            'paid_to' => ['nullable', 'string', 'max:120'],
            'reference' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:1000'],
        ], ['amount.regex' => 'Enter an amount with up to 2 decimals.', 'amount.not_regex' => 'The amount must be more than zero.',
            'spent_on.before_or_equal' => 'The date cannot be in the future.']);
        $expense = DB::transaction(function () use ($data, $request) {
            $expense = Expense::create($data + ['recorded_by' => $request->user()->id]);
            AuditLog::create(['actor_id' => $request->user()->id, 'action' => 'expense.recorded', 'subject_type' => 'expense',
                'subject_id' => $expense->id, 'changes' => ['after' => $expense->only(['branch_id', 'expense_category_id', 'spent_on', 'amount', 'method', 'paid_to'])], 'created_at' => now()]);

            return $expense;
        });

        return redirect()->route('expenses.index')->with('success', 'Expense of '.currency_format($expense->amount).' recorded.');
    }

    public function void(Request $request, Expense $expense)
    {
        $data = $request->validate(['void_reason' => 'required|string|min:5|max:500']);
        if ($expense->isVoided()) {
            throw ValidationException::withMessages(['void_reason' => 'This expense is already voided.']);
        }
        DB::transaction(function () use ($expense, $data, $request) {
            $expense->forceFill(['voided_at' => now(), 'voided_by' => $request->user()->id, 'void_reason' => $data['void_reason']])->save();
            AuditLog::create(['actor_id' => $request->user()->id, 'action' => 'expense.voided', 'subject_type' => 'expense',
                'subject_id' => $expense->id, 'changes' => ['reason' => $data['void_reason'], 'amount' => $expense->amount], 'created_at' => now()]);
        });

        return back()->with('success', 'Expense voided. It stays in the list as voided and no longer counts.');
    }

    public function categories()
    {
        return view('expenses.categories', ['categories' => ExpenseCategory::withCount('expenses')->orderBy('name')->get()]);
    }

    public function storeCategory(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:80|unique:expense_categories,name']);
        $category = ExpenseCategory::create(['name' => trim($data['name']), 'is_active' => true]);
        AuditLog::create(['actor_id' => $request->user()->id, 'action' => 'expense_category.created', 'subject_type' => 'expense_category',
            'subject_id' => $category->id, 'changes' => ['name' => $category->name], 'created_at' => now()]);

        return redirect()->route('expenses.categories')->with('success', "Category {$category->name} added.");
    }

    public function updateCategory(Request $request, ExpenseCategory $category)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80', Rule::unique('expense_categories', 'name')->ignore($category->id)],
            'is_active' => 'required|boolean']);
        $before = $category->only(['name', 'is_active']);
        $category->update(['name' => trim($data['name']), 'is_active' => (bool) $data['is_active']]);
        AuditLog::create(['actor_id' => $request->user()->id, 'action' => 'expense_category.updated', 'subject_type' => 'expense_category',
            'subject_id' => $category->id, 'changes' => ['before' => $before, 'after' => $category->only(['name', 'is_active'])], 'created_at' => now()]);

        return redirect()->route('expenses.categories')->with('success', "Category {$category->name} saved.");
    }
}
