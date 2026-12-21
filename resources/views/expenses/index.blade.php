@extends('layouts.admin')
@section('title', 'Expenses')
@section('content')
<x-list.header icon="fa-receipt" title="Expenses" eyebrow="Finance" subtitle="Branch running costs. An expense is final once saved; void it with a reason if it was wrong.">
    @if(can_route('reports.profit-loss'))<a class="btn btn-outline-primary" href="{{ route('reports.profit-loss') }}"><i class="fas fa-scale-balanced me-1" aria-hidden="true"></i>Profit &amp; loss</a>@endif
    @if(can_route('expenses.categories'))<a class="btn btn-outline-secondary" href="{{ route('expenses.categories') }}"><i class="fas fa-tags me-1" aria-hidden="true"></i>Categories</a>@endif
    @if(can_route('expenses.create'))<a class="btn btn-primary" href="{{ route('expenses.create') }}"><i class="fas fa-plus me-1" aria-hidden="true"></i>Add expense</a>@endif
</x-list.header>
<x-list.kpis :items="$kpis" />
@error('void_reason')<div class="alert alert-danger" role="alert">{{ $message }}</div>@enderror
<div class="panel list-panel">
    <x-list.toolbar :filters="$filters" search="Search paid to, reference or note…" :csv="true" />
    <div class="table-responsive">
        <table class="table list-table align-middle">
            <thead><tr>
                <x-list.th sort="date" default="-date">Date</x-list.th>
                <th scope="col">Category</th>
                <th scope="col">Paid to</th>
                <th scope="col">Method</th>
                <x-list.th sort="amount" default="-date" class="num">Amount</x-list.th>
                <th scope="col">Recorded by</th>
                <th scope="col">Status</th>
                <th scope="col"><span class="visually-hidden">Actions</span></th>
            </tr></thead>
            <tbody>
            @forelse($expenses as $expense)
                <tr @class(['text-muted' => $expense->isVoided()])>
                    <td>{{ $expense->spent_on->format('d M Y') }}@if(app(\App\Support\BranchContext::class)->isAll() && $expense->branch)<span class="cell-sub">{{ $expense->branch->code }}</span>@endif</td>
                    <td>{{ $expense->category?->name }}</td>
                    <td><span class="cell-main">{{ $expense->paid_to ?: '—' }}</span>@if($expense->note)<span class="cell-sub">{{ \Illuminate\Support\Str::limit($expense->note, 80) }}</span>@endif</td>
                    <td>{{ $expense->methodLabel() }}@if($expense->reference)<span class="cell-sub">{{ $expense->reference }}</span>@endif</td>
                    <td class="num">@if($expense->isVoided())<s>{{ currency_format($expense->amount) }}</s>@else{{ currency_format($expense->amount) }}@endif</td>
                    <td>{{ $expense->recorder?->name }}<span class="cell-sub">{{ $expense->created_at?->format('d M Y h:i A') }}</span></td>
                    <td>
                        @if($expense->isVoided())
                            <x-list.status value="reversed" label="Voided" />
                            <span class="cell-sub">{{ $expense->voider?->name }} · {{ $expense->voided_at->format('d M Y') }}: {{ $expense->void_reason }}</span>
                        @else
                            <x-list.status value="active" label="Active" />
                        @endif
                    </td>
                    <td class="text-end">
                        @if(! $expense->isVoided() && can_route('expenses.void'))
                            <details class="text-start">
                                <summary class="btn btn-outline-danger btn-sm">Void</summary>
                                <form method="post" action="{{ route('expenses.void', $expense) }}" class="mt-2">
                                    @csrf
                                    <label class="form-label small" for="void_reason_{{ $expense->id }}">Reason</label>
                                    <input class="form-control form-control-sm mb-2" id="void_reason_{{ $expense->id }}" name="void_reason" minlength="5" maxlength="500" required>
                                    <button class="btn btn-danger btn-sm" type="submit">Void expense</button>
                                </form>
                            </details>
                        @endif
                    </td>
                </tr>
            @empty
                <x-list.empty :colspan="8" message="No expenses match these filters." />
            @endforelse
            </tbody>
        </table>
    </div>
    <x-list.footer :paginator="$expenses" label="expenses" />
</div>
@endsection
