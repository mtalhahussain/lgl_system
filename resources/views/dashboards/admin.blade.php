@extends('layouts.admin')
@section('title', 'Admin Dashboard')
@section('content')
<div class="page-heading">
    <div><div class="eyebrow">OVERVIEW</div><h1><i class="fas fa-tachometer-alt me-2 text-primary" aria-hidden="true"></i>Admin Dashboard</h1><p class="page-subtitle">Welcome back, {{ explode(' ', auth()->user()->name)[0] }}. Here’s your institute at a glance.</p></div>
    @if(can_route('students.create'))<a class="btn btn-primary" href="{{ route('students.create') }}"><i class="fas fa-plus me-2" aria-hidden="true"></i>New admission</a>@endif
</div>
<div class="tw:grid tw:grid-cols-1 tw:gap-4 tw:sm:grid-cols-2 tw:xl:grid-cols-4 tw:mb-6">
    @foreach($stats as $label => $value)
        <div class="panel metric"><div><div class="metric-label">{{ $label }}</div><div class="metric-value">{{ number_format($value) }}</div><div class="metric-note">Currently active</div></div><span class="metric-icon {{ ['text-accent','text-navy','text-gold-ink'][$loop->index % 3] }}"><i class="fas {{ ['fa-user-graduate','fa-chalkboard-teacher','fa-layer-group'][$loop->index % 3] }}" aria-hidden="true"></i></span></div>
    @endforeach
    <div class="panel metric"><div><div class="metric-label">This month collected</div><div class="metric-value metric-value-sm">{{ $finance ? currency_format($finance['This month net collected']) : 'Unavailable' }}</div><div class="metric-note">Net of period reversals</div></div><span class="metric-icon" class="text-teal"><i class="fas fa-wallet" aria-hidden="true"></i></span></div>
    @if($profitLoss)
        <a class="panel metric color-inherit" href="{{ route('expenses.index') }}"><div><div class="metric-label">This month expenses</div><div class="metric-value metric-value-sm">{{ \App\Services\ProfitLossService::format($profitLoss['expenses']) }}</div><div class="metric-note">Salaries paid {{ \App\Services\ProfitLossService::format($profitLoss['salaries']) }}</div></div><span class="metric-icon text-accent"><i class="fas fa-receipt" aria-hidden="true"></i></span></a>
        <a class="panel metric color-inherit" href="{{ route('reports.profit-loss') }}"><div><div class="metric-label">This month net</div><div class="metric-value metric-value-sm">{{ \App\Services\ProfitLossService::format($profitLoss['net']) }}</div><div class="metric-note">Fees − refunds − salaries − expenses</div></div><span class="metric-icon text-navy"><i class="fas fa-scale-balanced" aria-hidden="true"></i></span></a>
    @endif
</div>
@include('dashboards.partials.batches-ending-soon')
@if($branchSummary)
<section class="panel tw:mb-6" aria-labelledby="branch-summary-heading">
    <div class="panel-heading"><h2 id="branch-summary-heading"><i class="fas fa-code-branch me-2 text-primary" aria-hidden="true"></i>Branches at a glance</h2><span class="page-subtitle">Totals above are for all branches together</span></div>
    <div class="table-responsive"><table class="table mb-0">
        <thead><tr><th scope="col">Branch</th><th scope="col" class="num">Active students</th><th scope="col" class="num">Teachers</th><th scope="col" class="num">Ongoing batches</th><th scope="col" class="num">Students with dues</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
        <tbody>
        @foreach($branchSummary as $row)
            <tr>
                <td><strong>{{ $row['branch']->name }}</strong> <span class="text-muted small">{{ $row['branch']->code }}</span>@unless($row['branch']->is_active) <span class="badge text-bg-secondary">Inactive</span>@endunless</td>
                <td class="num">{{ number_format($row['students']) }}</td>
                <td class="num">{{ number_format($row['teachers']) }}</td>
                <td class="num">{{ number_format($row['batches']) }}</td>
                <td class="num">{{ number_format($row['owing']) }}</td>
                <td class="text-end">
                    @if($row['branch']->is_active)
                        <form method="POST" action="{{ route('branch-context.switch') }}" class="d-inline">
                            @csrf
                            <input type="hidden" name="branch" value="{{ $row['branch']->id }}">
                            <button class="btn btn-outline-primary btn-sm" type="submit" aria-label="Work in {{ $row['branch']->name }}">Open</button>
                        </form>
                    @endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
</section>
@endif
<div class="tw:grid tw:grid-cols-1 tw:gap-5 tw:xl:grid-cols-3 tw:mb-6">
    <section class="panel tw:xl:col-span-2">
        <div class="panel-heading"><h2>Recent admissions</h2><a href="{{ route('students.index') }}" class="link-mini">View all <i class="fas fa-arrow-right ms-1" aria-hidden="true"></i></a></div>
        <div class="table-responsive"><table class="table"><thead><tr><th>STUDENT</th><th>BATCH</th><th>STATUS</th><th></th></tr></thead><tbody>
            @forelse($recent as $row)
                <tr><td><div class="person-cell"><span class="user-avatar">{{ mb_substr($row->student->name, 0, 1) }}</span><div><strong>{{ $row->student->name }}</strong><small>{{ $row->student->student_id }} · Enrollment #{{ $row->id }}</small></div></div></td><td>{{ $row->batch->name }}</td><td><span class="status-pill">{{ $row->status }}</span></td><td><a href="{{ \App\Support\EnrollmentLink::detail($row) }}" aria-label="View enrollment for {{ $row->student->name }}" class="text-slate-muted"><i class="fas fa-arrow-right" aria-hidden="true"></i></a></td></tr>
            @empty<tr><td colspan="4" class="empty-state">No admissions yet. Create your first admission to get started.</td></tr>@endforelse
        </tbody></table></div>
    </section>
    <section class="panel">
        <div class="panel-heading"><h2>Fee overview</h2><span class="status-pill">Ledger</span></div>
        <div class="fee-overview-body">
            <p class="page-subtitle fee-overview-subtitle">All-time collection and scheduled debt</p>
            @if($finance)
                @php
                    $collected = \App\Support\Money::minor($finance['Net collected']);
                    $outstanding = \App\Support\Money::minor($finance['Outstanding']);
                    $ratio = ($collected + $outstanding) > 0 ? round($collected / ($collected + $outstanding) * 100) : 0;
                @endphp
                <div class="fee-overview-ratio">{{ $ratio }}<span>%</span></div>
                <progress class="fee-overview-progress" aria-label="Scheduled fees collected" value="{{ $ratio }}" max="100">{{ $ratio }}%</progress>
                @foreach($finance as $label => $amount)<div class="finance-row"><span>{{ $label }}</span><strong>{{ currency_format($amount) }}</strong></div>@endforeach
            @else<p class="empty-state">Fee collection is temporarily unavailable.</p>@endif
            <a class="btn btn-outline-primary w-100 mt-3" href="{{ route('fees.index') }}">Manage collections <i class="fas fa-arrow-right ms-2" aria-hidden="true"></i></a>
        </div>
    </section>
</div>
<section class="panel"><div class="panel-heading"><h2>Your workspace</h2><span class="page-subtitle">Everyday essentials</span></div><div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-3 tw:gap-4 tw:p-5">
    @foreach([['students.index','fa-users','People','Manage student records'],['attendance.index','fa-clipboard-check','Attendance','Review class attendance'],['reports.index','fa-chart-bar','Reports','Explore institute activity']] as [$destination, $icon, $label, $description])
        <a href="{{ route($destination) }}" class="tw:flex tw:items-center tw:gap-4 color-inherit"><span class="metric-icon icon-flat"><i class="fas {{ $icon }}" aria-hidden="true"></i></span><span><strong class="fs-12">{{ $label }}</strong><small class="fs-11-muted mt-3px">{{ $description }}</small></span></a>
    @endforeach
</div></section>
@endsection
