@php
    $net = \App\Support\Money::decimal(max(0, $enrollment->payableMinor()));
    $progress = (int) min(100, round($enrollment->payment_progress_percentage));
    $installments = $enrollment->feeInstallments->sortBy('due_date');
    $rejoining = $enrollment->status === 'dropped' && can_route('enrollments.transfer');
    $showActions = $enrollment->batch_id && $enrollment->status === 'active'
        && (can_route('enrollments.withdraw') || can_route('enrollments.transfer') || can_route('enrollments.correct-batch'));
@endphp
@if(!$enrollment->batch_id)
    <div class="alert alert-info">Awaiting batch assignment. Fee schedule and received payments are already recorded.</div>
    @if($enrollment->status === 'active' && can_route('enrollments.assign-batch'))
        <section class="panel mb-3"><div class="panel-heading"><h2>Assign first batch</h2></div><div class="pad-panel-sm">
            <form method="post" action="{{ route('enrollments.assign-batch', $enrollment) }}">
                @csrf
                <label class="form-label" for="assign_batch_id">Batch for {{ $enrollment->batch->course->level }}</label>
                <select class="form-select mb-2" id="assign_batch_id" name="batch_id" required>
                    <option value="">Choose an available batch</option>
                    @foreach($transferBatches as $batch)<option value="{{ $batch->id }}">{{ $batch->name }}</option>@endforeach
                </select>
                <button class="btn btn-primary">Assign batch</button>
                <p class="form-text">Existing fees, installments, payments and receipts stay unchanged.</p>
            </form>
        </div></section>
    @endif
@endif
@if($enrollment->levelPlan)
    @php $plan = $enrollment->levelPlan; @endphp
    <div class="alert alert-info">Part of multi-level plan {{ $plan->label }} ({{ currency_format($plan->price) }}, {{ strtolower(\App\Models\LevelPlan::MODES[$plan->payment_mode] ?? $plan->payment_mode) }}). This level's share is {{ currency_format($plan->shareFor($enrollment->batch->course->level)) }}; the price is fixed by the plan.
        @if($plan->status !== 'active') Plan {{ $plan->status }}.@elseif($plan->isNextDue()) Next level {{ $plan->nextLevel() }} is due.@elseif($plan->nextLevel()) Next level {{ $plan->nextLevel() }} opens after this batch completes.@endif
        @if(can_route('level-plans.index'))<a class="ms-1" href="{{ route('level-plans.index', ['status' => $plan->isNextDue() ? 'due' : $plan->status, 'student' => $plan->student_id]) }}">View plan</a>@endif
    </div>
@endif
@if($enrollment->enrollment_package_id)
    <div class="alert alert-info">Part of a multi-level package. <a href="{{ route('enrollment-packages.show', $enrollment->enrollment_package_id) }}">View package agreement</a>. Module prices are fixed by the package agreement.</div>
@endif

@if($enrollment->status === 'dropped')
    <div class="alert alert-secondary">Withdrawn {{ $enrollment->dropout_date?->format('d M Y') }}: {{ $enrollment->dropout_reason }}. Agreement and debt are retained.
        @if($rejoining)<a class="btn btn-outline-primary ms-2" href="#transfer-batch">Transfer batch</a>@endif
    </div>
@elseif($enrollment->status === 'transferred')
    @if($enrollment->dropout_date)<div class="alert alert-secondary">Withdrawn {{ $enrollment->dropout_date->format('d M Y') }}: {{ $enrollment->dropout_reason }}</div>@endif
    <div class="alert alert-secondary">Transferred {{ $enrollment->transfer_date?->format('d M Y') }} to {{ $enrollment->transferredToBatch?->name ?? 'another batch' }}. Schedule moved to the new enrollment.</div>
@endif

<div class="tw:grid tw:grid-cols-1 tw:gap-5 tw:xl:grid-cols-3 tw:mb-6">
    <section class="panel" aria-labelledby="fee-heading">
        <div class="panel-heading"><h2 id="fee-heading">Fee agreement</h2><span class="status-pill">{{ $progress }}% paid</span></div>
        <div class="pad-panel-body-lg">
            <div class="finance-row"><span>Level fee</span><strong>{{ currency_format($enrollment->total_fee) }}</strong></div>
            <div class="finance-row"><span>Discount</span><strong>{{ currency_format($enrollment->discount_amount) }}</strong></div>
            <div class="finance-row"><span>Net payable</span><strong>{{ currency_format($net) }}</strong></div>
            @if(\App\Support\Money::minor($enrollment->refunded_amount ?? '0') > 0)
                <div class="finance-row"><span>Paid</span><strong>{{ currency_format($enrollment->paid_amount) }}</strong></div>
                <div class="finance-row"><span>Refunded</span><strong>− {{ currency_format($enrollment->refunded_amount) }}</strong></div>
                <div class="finance-row"><span>Net paid</span><strong>{{ currency_format($enrollment->net_paid) }}</strong></div>
            @else
                <div class="finance-row"><span>Paid</span><strong>{{ currency_format($enrollment->paid_amount) }}</strong></div>
            @endif
            <div class="finance-row"><span>Outstanding</span><strong>{{ currency_format($enrollment->remaining_fee) }}</strong></div>
            <div class="balance-bar mt-3" role="progressbar" aria-label="Fee paid" aria-valuenow="{{ $progress }}" aria-valuemin="0" aria-valuemax="99999999.99"><span class="{{ pct_class($progress) }}"></span></div>
            @include('admin.people.discount')
        </div>
    </section>
    <section class="panel tw:xl:col-span-2" aria-labelledby="installments-heading">
        <div class="panel-heading"><h2 id="installments-heading">Installments</h2><span class="page-subtitle">{{ $installments->count() }} scheduled</span></div>
        <div class="table-responsive"><table class="table list-table">
            <thead><tr><th scope="col">Due date</th><th scope="col" class="num">Scheduled</th><th scope="col" class="num">Outstanding</th><th scope="col">Status</th></tr></thead>
            <tbody>
            @forelse($installments as $installment)
                @php
                    $open = \App\Support\Money::minor($installment->outstanding_amount) > 0;
                    $state = ! $open ? 'paid' : ($installment->due_date->lt(today()) ? 'overdue' : 'due');
                @endphp
                <tr>
                    <td>{{ $installment->due_date->format('d M Y') }}</td>
                    <td class="num">{{ currency_format($installment->amount) }}</td>
                    <td class="num">{{ currency_format($installment->outstanding_amount) }}</td>
                    <td><x-list.status :value="$state" /></td>
                </tr>
            @empty
                <tr><td colspan="4" class="empty-state">No installment schedule.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        @if(\App\Support\Money::minor($enrollment->refunded_amount ?? '0') > 0)
            <p class="form-text px-4 pb-3 mb-0">Paid installments include {{ currency_format($enrollment->refunded_amount) }} that was later refunded.</p>
        @endif
    </section>
</div>

@if($enrollment->charges->isNotEmpty())
    <section class="panel tw:mb-6" aria-labelledby="charges-heading">
        <div class="panel-heading"><h2 id="charges-heading">Separate charges</h2><span class="page-subtitle">Not part of the level fee or installments</span></div>
        <div class="table-responsive"><table class="table list-table">
            <thead><tr><th scope="col">Charge</th><th scope="col">Added</th><th scope="col" class="num">Amount</th><th scope="col" class="num">Outstanding</th><th scope="col">Receipts</th><th scope="col"><span class="visually-hidden">Collect</span></th></tr></thead>
            <tbody>
            @foreach($enrollment->charges->sortBy('id') as $charge)
                @php
                    $due = $charge->dueMinor();
                    // Suggest the next unpaid package installment; any amount up to the balance is accepted.
                    $suggested = $charge->scheduleRows()->firstWhere('outstanding', '>', 0)->outstanding ?? $due;
                @endphp
                <tr>
                    <td><span class="cell-main">{{ $charge->label }}</span>@if($charge->note)<span class="cell-sub">{{ $charge->note }}</span>@endif</td>
                    <td>{{ $charge->created_at?->format('d M Y') }}</td>
                    <td class="num">{{ currency_format($charge->amount) }}</td>
                    <td class="num">{{ currency_format(\App\Support\Money::decimal($due)) }}
                        @if(\App\Support\Money::minor($charge->reduced_amount ?? '0') > 0)<span class="cell-sub">Reduced by {{ currency_format($charge->reduced_amount) }}</span>@endif
                        @foreach($charge->refunds as $refund)<span class="cell-sub">Refunded {{ currency_format($refund->amount) }} ({{ $refund->voucher_number }})</span>@endforeach
                    </td>
                    <td>
                        @forelse($charge->payments->sortBy('id') as $payment)
                            <span class="d-block">@if(can_route('payments.show'))<a href="{{ route('payments.show', $payment) }}">{{ $payment->receipt_number }}</a>@else{{ $payment->receipt_number }}@endif
                                · {{ currency_format($payment->amount) }}@if($payment->reversal) <x-list.status value="reversed" />@endif</span>
                        @empty
                            <span class="text-muted">—</span>
                        @endforelse
                    </td>
                    <td class="text-end">
                        @if($due > 0 && $enrollment->status !== 'transferred' && can_route('charges.pay'))
                            <details class="d-print-none">
                                <summary class="fw-semibold summary-sm">Collect</summary>
                                <form class="mt-2 text-start" method="post" action="{{ route('charges.pay', $charge) }}">
                                    @csrf
                                    <input type="hidden" name="submission_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                    <label class="form-label" for="charge_amount_{{ $charge->id }}">Amount</label>
                                    <input class="form-control mb-2" id="charge_amount_{{ $charge->id }}" name="amount" type="number" min="0.01" step="0.01" max="{{ \App\Support\Money::decimal($due) }}" value="{{ \App\Support\Money::decimal($suggested) }}" required>
                                    <label class="form-label" for="charge_method_{{ $charge->id }}">Method</label>
                                    <select class="form-select mb-2" id="charge_method_{{ $charge->id }}" name="method">
                                        @foreach(['cash' => 'Cash', 'bank' => 'Bank', 'card' => 'Card', 'jazzcash' => 'JazzCash', 'easypaisa' => 'Easypaisa'] as $method => $label)<option value="{{ $method }}">{{ $label }}</option>@endforeach
                                    </select>
                                    <button class="btn btn-primary w-100">Record {{ strtolower($charge->label) }}</button>
                                </form>
                            </details>
                        @endif
                        @if($enrollment->status !== 'transferred' && can_route('charges.reduce') && ($charge->type !== 'plan' || $enrollment->levelPlan?->status !== 'cancelled'))
                            @php
                                $agreed = \App\Support\Money::minor($charge->amount);
                                $paid = $charge->keptMinor();
                                $discount = $agreed - $charge->payableMinor();
                                $revision = $charge->latestAdjustment()?->id ?? 0;
                            @endphp
                            @foreach(['discount', 'correct'] as $action)
                                @php $correcting = $action === 'correct'; @endphp
                                @continue($correcting ? (!$discount || !$revision || !auth()->user()->isAdmin()) : !$due)
                                <details class="d-print-none mt-1" @if(old('charge_id') == $charge->id && old('charge_action') === $action) open @endif>
                                    <summary class="summary-sm">{{ $correcting ? 'Correct discount' : 'Additional discount' }}</summary>
                                    <form class="mt-2 text-start" method="post" action="{{ route('charges.reduce', $charge) }}"
                                          data-page-module="charge-discount" data-agreed="{{ $agreed }}" data-paid="{{ $paid }}"
                                          data-current="{{ $discount }}" data-currency="{{ currency_symbol() }}" data-confirm="Save this discount?">
                                        @csrf @method('PATCH')
                                        <input type="hidden" name="charge_id" value="{{ $charge->id }}">
                                        <input type="hidden" name="charge_action" value="{{ $action }}">
                                        <input type="hidden" name="charge_revision" value="{{ $revision }}">
                                        <input type="hidden" name="charge_paid" value="{{ $paid }}">
                                        <div>Agreed fee: {{ currency_format($charge->amount) }}</div>
                                        <div>Already paid: {{ currency_format(\App\Support\Money::decimal($paid)) }}</div>
                                        @if($discount)<div>Current extra discount: {{ currency_format($charge->reduced_amount) }}</div>@endif
                                        <label class="form-label mt-2" for="{{ $action }}_{{ $charge->id }}">{{ $correcting ? 'Corrected total extra discount' : 'Discount to add' }}</label>
                                        <input class="form-control" id="{{ $action }}_{{ $charge->id }}" name="charge_discount" type="number" step="0.01"
                                               min="{{ $correcting ? '0.00' : '0.01' }}"
                                               max="{{ \App\Support\Money::decimal($correcting ? $discount - 1 : $due) }}" required>
                                        <p class="form-text">{{ $correcting ? 'Enter a smaller discount, or 0 to remove it.' : 'Enter only the new discount. Record payments separately.' }}</p>
                                        <div class="fw-bold mb-2" aria-live="polite" data-preview></div>
                                        <label class="form-label" for="reason_{{ $action }}_{{ $charge->id }}">Reason</label>
                                        <input class="form-control mb-2" id="reason_{{ $action }}_{{ $charge->id }}" name="charge_reason" minlength="5" maxlength="500" required>
                                        <button class="btn btn-outline-secondary w-100" disabled>{{ $correcting ? 'Save correction' : 'Apply discount' }}</button>
                                    </form>
                                </details>
                            @endforeach
                            @if(old('charge_id') == $charge->id)
                                @error('charge_discount')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                                @error('charge_reason')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                            @endif
                        @endif
                    </td>
                </tr>
                @if($charge->installments->isNotEmpty())
                    <tr><td colspan="6">@include('partials.charge-schedule')</td></tr>
                @endif
            @endforeach
            </tbody>
        </table></div>
    </section>
@endif

<div @class(['tw:grid tw:grid-cols-1 tw:gap-5', 'tw:xl:grid-cols-3' => $showActions])>
    <section @class(['panel', 'tw:xl:col-span-2' => $showActions]) aria-labelledby="payments-heading">
        <div class="panel-heading"><h2 id="payments-heading">Level fee payments</h2></div>
        <div class="table-responsive"><table class="table list-table">
            <thead><tr><th scope="col">Receipt</th><th scope="col">Date</th><th scope="col">Method</th><th scope="col" class="num">Amount</th><th scope="col">Status</th></tr></thead>
            <tbody>
            @forelse($enrollment->payments->sortByDesc('id') as $payment)
                <tr>
                    <td>@if(can_route('payments.show'))<a href="{{ route('payments.show', $payment) }}">{{ $payment->receipt_number }}</a>@else{{ $payment->receipt_number }}@endif</td>
                    <td>{{ $payment->paid_at?->format('d M Y') ?? '—' }}</td>
                    <td>{{ ucfirst($payment->method) }}</td>
                    <td class="num">{{ currency_format($payment->amount) }}</td>
                    <td><x-list.status :value="$payment->reversal ? 'reversed' : 'paid'" /></td>
                </tr>
            @empty
                <tr><td colspan="5" class="empty-state">No payments yet. Record one from the fee ledger.</td></tr>
            @endforelse
            @foreach($enrollment->refunds->sortByDesc('id') as $refund)
                <tr>
                    <td>@if(can_route('refunds.show'))<a href="{{ route('refunds.show', $refund) }}">{{ $refund->voucher_number }}</a>@else{{ $refund->voucher_number }}@endif<span class="cell-sub">{{ $refund->reason }}</span></td>
                    <td>{{ $refund->refunded_at->format('d M Y') }}</td>
                    <td>{{ \App\Services\PaymentService::REFUND_METHODS[$refund->method] ?? $refund->method }}</td>
                    <td class="num">− {{ currency_format($refund->amount) }}</td>
                    <td><x-list.status value="refund" label="refund" class="tone-muted" /></td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    </section>
    @if($showActions || $rejoining)
        <section class="panel d-print-none" aria-labelledby="actions-heading">
            <div class="panel-heading"><h2 id="actions-heading">{{ $rejoining ? 'Transfer batch' : 'Change enrollment' }}</h2></div>
            <div class="pad-panel-sm">
                @include('admin.people.correct-batch')
                @if(can_route('enrollments.transfer'))
                    <div id="transfer-batch">
                        @if($transferBatches->isEmpty())
                            <p class="form-text">No eligible batch available. Please create a batch at the same level.</p>
                        @else
                            <form method="post" action="{{ route('enrollments.transfer', $enrollment) }}" data-confirm="Transfer this student to the selected batch and keep the existing fee plan?">
                                @csrf
                                <input type="hidden" name="source_status" value="{{ $enrollment->status }}">
                                <input type="hidden" name="source_batch_id" value="{{ $enrollment->batch_id }}">
                                <label class="form-label required" for="new_batch_id">Transfer to batch</label>
                                <select id="new_batch_id" name="new_batch_id" class="form-select mb-2" required>
                                    <option value="">Choose a same-level batch</option>
                                    @foreach($transferBatches as $batch)
                                        @php
                                            $times = $batch->orderedSchedules()->map(fn ($slot) => ucfirst($slot->weekday).' '.$slot->start_time->format('g:i A').' - '.$slot->end_time->format('g:i A'))->implode(', ');
                                        @endphp
                                        <option value="{{ $batch->id }}" @selected(old('new_batch_id') == $batch->id)>{{ $batch->name }} | {{ $batch->teacher?->name ?? 'Unassigned' }} | {{ $times ?: 'Schedule pending' }}</option>
                                    @endforeach
                                </select>
                                <label class="form-label required" for="transfer_date">Transfer date</label>
                                <input type="date" class="form-control mb-2" id="transfer_date" name="transfer_date" min="{{ ($enrollment->dropout_date ?? $enrollment->enrollment_date)->toDateString() }}" max="{{ today()->toDateString() }}" value="{{ old('transfer_date', today()->toDateString()) }}" required>
                                <label class="form-label required" for="transfer_reason">Transfer reason</label>
                                <input class="form-control mb-2" id="transfer_reason" name="transfer_reason" value="{{ old('transfer_reason') }}" minlength="5" maxlength="500" required>
                                @unless($rejoining || $enrollment->enrollment_package_id)
                                    <label class="form-label" for="transfer_charge">Transfer charge ({{ setting('currency_code', 'PKR') }})</label>
                                    <input class="form-control mb-2 @error('transfer_charge') is-invalid @enderror" id="transfer_charge" name="transfer_charge" type="number" min="0" max="99999999.99" step="0.01" value="{{ old('transfer_charge', 0) }}">
                                    @error('transfer_charge')<div class="invalid-feedback d-block mb-2">{{ $message }}</div>@enderror
                                    <p class="form-text mt-0 mb-2">Collected separately on its own receipt. Leave at 0 for no charge.</p>
                                @endunless
                                <button class="btn btn-outline-primary w-100">Transfer batch</button>
                                <p class="form-text">Attendance switches on this date. Payments, discounts and installments carry over.</p>
                            </form>
                        @endif
                    </div>
                    @unless($rejoining)<hr>@endunless
                @endif
                @if(! $rejoining && can_route('enrollments.withdraw'))<form method="post" action="{{ route('enrollments.withdraw', $enrollment) }}" data-confirm="Withdraw this enrollment? Existing debt remains due.">
                    @csrf @method('PATCH')
                    <label class="form-label" for="dropout_reason">Withdrawal reason</label>
                    <input class="form-control mb-2" id="dropout_reason" name="dropout_reason" minlength="5" maxlength="500" required>
                    <button class="btn btn-outline-danger w-100">Withdraw enrollment</button>
                    <p class="form-text">The agreement, debt and payment history are kept; no refund is issued.</p>
                </form>@endif
            </div>
        </section>
    @endif
</div>
