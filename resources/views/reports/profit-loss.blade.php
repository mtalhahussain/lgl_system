@extends('layouts.admin')
@section('title', 'Profit & loss')
@section('content')
@php $fmt = fn (int $minor) => \App\Services\ProfitLossService::format($minor); @endphp
<a class="back-link" href="{{ route('reports.index') }}"><i class="fas fa-arrow-left" aria-hidden="true"></i>Back to Reports</a>
<x-list.header icon="fa-scale-balanced" title="Profit & loss" eyebrow="Finance" :subtitle="$month->format('F Y').' · fees collected minus refunds, salaries paid and expenses ('.app(\App\Support\BranchContext::class)->label().')'">
    <a class="btn btn-outline-secondary" href="{{ route('reports.profit-loss', ['month' => $month->format('Y-m'), 'export' => 'csv']) }}"><i class="fas fa-file-csv me-1" aria-hidden="true"></i>CSV</a>
    @if(can_route('expenses.index'))<a class="btn btn-outline-primary" href="{{ route('expenses.index') }}"><i class="fas fa-receipt me-1" aria-hidden="true"></i>Expenses</a>@endif
</x-list.header>
<form method="get" action="{{ route('reports.profit-loss') }}" class="d-flex flex-wrap align-items-end gap-2 mb-3" aria-label="Choose month">
    <a class="btn btn-outline-secondary" href="{{ route('reports.profit-loss', ['month' => $month->copy()->subMonthNoOverflow()->format('Y-m')]) }}" aria-label="Previous month"><i class="fas fa-chevron-left" aria-hidden="true"></i></a>
    <div>
        <label class="form-label small mb-1" for="pl_month">Month</label>
        <input class="form-control" type="month" id="pl_month" name="month" max="{{ now()->format('Y-m') }}" value="{{ $month->format('Y-m') }}">
    </div>
    <button class="btn btn-primary">Show</button>
    @unless($isCurrent)
        <a class="btn btn-outline-secondary" href="{{ route('reports.profit-loss', ['month' => $month->copy()->addMonthNoOverflow()->format('Y-m')]) }}" aria-label="Next month"><i class="fas fa-chevron-right" aria-hidden="true"></i></a>
        <a class="btn btn-link" href="{{ route('reports.profit-loss') }}">This month</a>
    @endunless
</form>
<x-list.kpis :items="[
    ['label' => 'Fees collected', 'value' => $fmt($total['fees']), 'icon' => 'fa-coins'],
    ['label' => 'Refunds + salaries', 'value' => $fmt($total['refunds'] + $total['salaries']), 'icon' => 'fa-hand-holding-usd'],
    ['label' => 'Expenses', 'value' => $fmt($total['expenses']), 'icon' => 'fa-receipt'],
    ['label' => 'Net', 'value' => $fmt($total['net']), 'icon' => 'fa-scale-balanced', 'note' => 'Previous month '.$fmt($previous['net'])],
]" />
<div class="tw:grid tw:grid-cols-1 tw:gap-5 tw:xl:grid-cols-3 tw:mb-6">
    <section class="panel tw:xl:col-span-2" aria-labelledby="pl-branches">
        <div class="panel-heading"><h2 id="pl-branches">By branch</h2></div>
        <div class="table-responsive"><table class="table list-table mb-0">
            <thead><tr><th scope="col">Branch</th>@foreach($lines as $label)<th scope="col" class="num">{{ $label }}</th>@endforeach<th scope="col" class="num">Net</th></tr></thead>
            <tbody>
            @forelse($branches as $id => $branch)
                <tr>
                    <td><strong>{{ $branch->name }}</strong> <span class="text-muted small">{{ $branch->code }}</span></td>
                    @foreach(array_keys($lines) as $line)<td class="num">{{ $fmt($rows[$id][$line]) }}</td>@endforeach
                    <td @class(['num', 'fw-semibold', 'text-danger' => $rows[$id]['net'] < 0])>{{ $fmt($rows[$id]['net']) }}</td>
                </tr>
            @empty
                <tr><td colspan="{{ count($lines) + 2 }}" class="empty-state">Nothing collected or spent in {{ $month->format('F Y') }}.</td></tr>
            @endforelse
            </tbody>
            @if($branches->count() > 1)
                <tfoot><tr><th scope="row">Total</th>@foreach(array_keys($lines) as $line)<td class="num fw-semibold">{{ $fmt($total[$line]) }}</td>@endforeach<td @class(['num', 'fw-semibold', 'text-danger' => $total['net'] < 0])>{{ $fmt($total['net']) }}</td></tr></tfoot>
            @endif
        </table></div>
    </section>
    <section class="panel" aria-labelledby="pl-categories">
        <div class="panel-heading"><h2 id="pl-categories">Expenses by category</h2></div>
        <div class="pad-panel">
            @forelse($categories as $category => $amount)
                <div class="finance-row"><span>{{ $category }}</span><strong>{{ $fmt($amount) }}</strong></div>
            @empty
                <p class="empty-state mb-0">No expenses this month.</p>
            @endforelse
        </div>
    </section>
</div>
<p class="form-text">Fees count payments made in the month that are not reversed; salaries count payouts made in the month that are not reversed; voided expenses are excluded. Figures are cash movements, not accrual accounting.</p>
@endsection
