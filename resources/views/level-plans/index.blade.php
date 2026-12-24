@extends('layouts.admin')
@section('title', 'Multi-level plans')
@section('content')
<x-list.header icon="fa-layer-group" title="Multi-level plans" eyebrow="Students"
    subtitle="Students eligible for consecutive levels at a fixed package price. Add the next level after each batch completes.">
    @if(can_route('students.index'))<a class="btn btn-outline-secondary" href="{{ route('students.index') }}"><i class="fas fa-arrow-left me-1" aria-hidden="true"></i>Students</a>@endif
</x-list.header>

<ul class="nav nav-pills mb-3">
    @foreach(\App\Http\Controllers\LevelPlanController::FILTERS as $key => $label)
        <li class="nav-item"><a @class(['nav-link', 'active' => $status === $key]) href="{{ route('level-plans.index', ['status' => $key] + request()->only('student')) }}">{{ $label }}@if(isset($counts[$key])) <span @class(['badge ms-1', 'text-bg-warning' => $key === 'due', 'text-bg-secondary' => $key === 'withdrawn'])>{{ $counts[$key] }}</span>@endif</a></li>
    @endforeach
</ul>

<div class="panel list-panel">
    <div class="table-responsive">
        <table class="table list-table">
            <thead><tr><th scope="col">Student</th><th scope="col">Plan</th><th scope="col" class="num">Package price</th><th scope="col">Levels</th><th scope="col">Status</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            @forelse($plans as $plan)
                @php
                    $pendingAdmission = $plan->enrollments->first(fn ($row) => $row->batch_id === null && $row->status === 'active');
                    $admitted = $plan->admissions();
                    $next = $plan->nextLevel();
                    $due = $plan->isNextDue();
                    $options = $due ? ($batches->get($next) ?? collect()) : collect();
                @endphp
                <tr>
                    <td>@if(can_route('students.show'))<a class="cell-main" href="{{ route('students.show', $plan->student_id) }}">{{ $plan->student?->name }}</a>@else<span class="cell-main">{{ $plan->student?->name }}</span>@endif<span class="cell-sub">{{ $plan->student?->student_id }}</span></td>
                    <td><span class="cell-main">{{ $plan->label }}</span><span class="cell-sub">{{ \App\Models\LevelPlan::MODES[$plan->payment_mode] ?? $plan->payment_mode }}</span></td>
                    <td class="num">{{ currency_format($plan->price) }}</td>
                    <td>
                        @foreach($plan->levels() as $level)
                            @php $row = $admitted->get($level); @endphp
                            <span class="d-block">{{ $level }} · {{ currency_format($plan->shareFor($level)) }} ·
                                @if($row)
                                    <a href="{{ \App\Support\EnrollmentLink::detail($row) }}">{{ $row->batch?->name }}</a> ({{ $row->status === 'dropped' ? 'withdrawn' : $row->status }})
                                @else
                                    <span class="text-muted">not admitted</span>
                                @endif
                            </span>
                        @endforeach
                    </td>
                    <td>
                        @php $withdrawn = $plan->withdrawnAdmission(); @endphp
                        @if($withdrawn)<x-list.status value="withdrawn" :label="'Withdrawn from '.$withdrawn->batch?->course?->level" />
                            <span class="cell-sub">Rejoin a same-level batch to continue the plan, or cancel it.
                                @if(can_route('enrollments.transfer'))<a href="{{ \App\Support\EnrollmentLink::detail($withdrawn) }}#transfer-batch">Rejoin</a>@endif</span>
                        @elseif($due && ($admitted->isEmpty() || $pendingAdmission))<x-list.status value="pending" label="Awaiting first batch" /><span class="cell-sub">Assign a {{ $next }} batch below. @if($pendingAdmission)Fees and received payments are on the saved admission.@else Admission fee: {{ currency_format($plan->pending_admission_fee) }}.@endif</span>
                        @elseif($due)<x-list.status value="due" :label="'Next: '.$next" />
                        @elseif($plan->status === 'active')<x-list.status value="active" :label="$next ? 'In progress' : 'Final level'" />
                        @else<x-list.status :value="$plan->status" />@endif
                        @if($plan->cancel_reason)<span class="cell-sub">{{ $plan->cancel_reason }}</span>@endif
                        @if($plan->status === 'cancelled' && $plan->paysWholePackage())
                            @foreach(app(\App\Services\LevelPlanService::class)->packageCharge($plan)?->refunds ?? [] as $refund)
                                <span class="cell-sub">Refund @if(can_route('refunds.show'))<a href="{{ route('refunds.show', $refund) }}">{{ $refund->voucher_number }}</a>@else{{ $refund->voucher_number }}@endif · {{ currency_format($refund->amount) }}</span>
                            @endforeach
                        @endif
                    </td>
                    <td class="text-end">
                        @if($due && $admitted->isEmpty() && can_route('level-plans.prepare'))
                            <details class="mb-2 text-start">
                                <summary class="fw-semibold summary-sm">Set fees now — assign batch later</summary>
                                <form class="mt-2" method="post" action="{{ route('level-plans.prepare', $plan) }}">
                                    @csrf
                                    @if($plan->payment_mode === 'per_level')
                                        <p class="form-text">Amounts must total {{ currency_format($plan->shareFor($plan->from_level)) }}.</p>
                                        @for($i = 0; $i < 12; $i++)
                                            <label class="form-label" for="prepare_amount_{{ $plan->id }}_{{ $i }}">Installment {{ $i + 1 }} amount</label>
                                            <input class="form-control mb-2" id="prepare_amount_{{ $plan->id }}_{{ $i }}" name="schedule[{{ $i }}][amount]" type="number" min="0" step="0.01" @required($i < 2)>
                                            <label class="form-label" for="prepare_date_{{ $plan->id }}_{{ $i }}">Due date</label>
                                            <input class="form-control mb-2" id="prepare_date_{{ $plan->id }}_{{ $i }}" name="schedule[{{ $i }}][due_date]" type="date" @required($i < 2)>
                                        @endfor
                                    @endif
                                    <button class="btn btn-primary">Create fee agreement</button>
                                </form>
                            </details>
                        @endif
                        @if($due && can_route('level-plans.next'))
                            <details class="mb-2 text-start">
                                <summary class="fw-semibold summary-sm">Add to {{ $next }}</summary>
                                @if($options->isEmpty())
                                    <p class="form-text">No open {{ $next }} batch with a free seat. Create one first.</p>
                                @else
                                    <form class="mt-2" method="post" action="{{ route('level-plans.next', $plan) }}" data-confirm="Admit {{ $plan->student?->name }} to {{ $next }} at the plan share {{ currency_format($plan->shareFor($next)) }}?">
                                        @csrf
                                        <label class="form-label required" for="batch_{{ $plan->id }}">{{ $next }} batch</label>
                                        <select class="form-select mb-2" id="batch_{{ $plan->id }}" name="batch_id" required>
                                            @foreach($options as $batch)
                                                <option value="{{ $batch->id }}">{{ $batch->name }} | {{ $batch->course->name }} | {{ $batch->teacher?->name ?? 'Unassigned' }} | {{ $batch->start_date?->format('d M Y') }}</option>
                                            @endforeach
                                        </select>
                                        @if($pendingAdmission)
                                            <p class="form-text">Fees and payments are already recorded. Assigning the batch keeps the existing agreement unchanged.</p>
                                        @elseif($plan->payment_mode === 'per_level' && $admitted->isEmpty())
                                            <p class="form-text">Enter at least two amounts and due dates totaling {{ currency_format($plan->shareFor($next)) }}. Charges are collected separately.</p>
                                            @for($i = 0; $i < 12; $i++)
                                                <div class="mb-2">
                                                    <label class="form-label" for="pending_amount_{{ $plan->id }}_{{ $i }}">Installment {{ $i + 1 }} amount</label>
                                                    <input class="form-control" id="pending_amount_{{ $plan->id }}_{{ $i }}" name="schedule[{{ $i }}][amount]" type="number" min="0" step="0.01" @required($i < 2)>
                                                    <label class="form-label" for="pending_date_{{ $plan->id }}_{{ $i }}">Due date</label>
                                                    <input class="form-control" id="pending_date_{{ $plan->id }}_{{ $i }}" name="schedule[{{ $i }}][due_date]" type="date" min="{{ today()->toDateString() }}" @required($i < 2)>
                                                </div>
                                            @endfor
                                        @elseif($plan->payment_mode === 'per_level')
                                            <label class="form-label" for="installments_{{ $plan->id }}">Installments</label>
                                            <select class="form-select mb-2" id="installments_{{ $plan->id }}" name="installments">
                                                @for($number = 1; $number <= 12; $number++)<option value="{{ $number }}">{{ $number === 1 ? '1 — full share due' : $number.' monthly installments' }}</option>@endfor
                                            </select>
                                            <details class="mb-2">
                                                <summary class="summary-sm">Custom amounts and dates</summary>
                                                <p class="form-text">Optional; replaces the monthly choice above. Fill at least two rows totaling {{ currency_format($plan->shareFor($next)) }}. Dates may fall in the same month.</p>
                                                @for($i = 0; $i < 12; $i++)
                                                    <div class="mb-2">
                                                        <label class="form-label" for="next_amount_{{ $plan->id }}_{{ $i }}">Installment {{ $i + 1 }} amount</label>
                                                        <input class="form-control" id="next_amount_{{ $plan->id }}_{{ $i }}" name="schedule[{{ $i }}][amount]" type="number" min="0" step="0.01">
                                                        <label class="form-label" for="next_date_{{ $plan->id }}_{{ $i }}">Due date</label>
                                                        <input class="form-control" id="next_date_{{ $plan->id }}_{{ $i }}" name="schedule[{{ $i }}][due_date]" type="date" min="{{ today()->toDateString() }}">
                                                    </div>
                                                @endfor
                                                <output class="d-block fw-semibold" data-schedule-total data-currency="{{ \App\Models\Setting::get('currency_code', 'PKR') }}" data-schedule-required="{{ \App\Support\Money::minor($plan->shareFor($next)) }}" hidden></output>
                                            </details>
                                        @else
                                            <p class="form-text">{{ $admitted->isEmpty() ? 'The full package charge is created on this first admission, for collection under Separate charges.' : 'Covered by the package charge: no new fee for this level.' }}</p>
                                        @endif
                                        <button class="btn btn-primary w-100">Add to {{ $next }}</button>
                                    </form>
                                @endif
                            </details>
                        @endif
                        @if($plan->status === 'active' && can_route('level-plans.cancel'))
                            <details class="text-start">
                                <summary class="summary-sm text-danger">Cancel plan</summary>
                                <form class="mt-2" method="post" action="{{ route('level-plans.cancel', $plan) }}" data-confirm="Cancel this plan? Admissions and payments already made stay unchanged.">
                                    @csrf @method('PATCH')
                                    <label class="form-label" for="cancel_reason_{{ $plan->id }}">Reason</label>
                                    <input class="form-control mb-2" id="cancel_reason_{{ $plan->id }}" name="cancel_reason" minlength="5" maxlength="500" required>
                                    @if($plan->paysWholePackage())
                                        @php
                                            $planService = app(\App\Services\LevelPlanService::class);
                                            $packageCharge = $planService->packageCharge($plan);
                                            $refundable = $planService->refundableMinor($plan);
                                        @endphp
                                        <p class="form-text mt-0 mb-2">Paid {{ currency_format(\App\Support\Money::decimal($packageCharge?->keptMinor() ?? 0)) }}, levels used {{ currency_format(\App\Support\Money::decimal($planService->usedMinor($plan))) }}. The package charge is reduced to the levels used.</p>
                                        @if($refundable > 0)
                                            <input type="hidden" name="submission_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                            <label class="form-label" for="refund_amount_{{ $plan->id }}">Refund (optional, up to {{ currency_format(\App\Support\Money::decimal($refundable)) }})</label>
                                            <input class="form-control mb-2" id="refund_amount_{{ $plan->id }}" name="refund_amount" type="number" min="0" step="0.01" max="{{ \App\Support\Money::decimal($refundable) }}" value="0">
                                            <label class="form-label" for="refund_method_{{ $plan->id }}">Refunded by</label>
                                            <select class="form-select mb-2" id="refund_method_{{ $plan->id }}" name="refund_method">
                                                <option value="">No refund</option>
                                                @foreach(\App\Services\PaymentService::REFUND_METHODS as $method => $label)<option value="{{ $method }}">{{ $label }}</option>@endforeach
                                            </select>
                                            <p class="form-text mt-0 mb-2">Leave 0 to keep the amount as credit.</p>
                                        @endif
                                    @endif
                                    <button class="btn btn-outline-danger w-100">Cancel plan</button>
                                </form>
                            </details>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="empty-state">{{ $status === 'due' ? 'No student is waiting for the next level.' : ($status === 'withdrawn' ? 'No plan student is withdrawn.' : 'No plans.') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
<template data-page-module="schedule-total"></template>
@endsection
