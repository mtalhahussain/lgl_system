@php
    $net = \App\Support\Money::decimal(max(0, $enrollment->payableMinor()));
    $progress = (int) min(100, round($enrollment->payment_progress_percentage));
    $installments = $enrollment->feeInstallments->sortBy('due_date');
    $rejoining = $enrollment->status === 'dropped' && can_route('enrollments.transfer');
    $showActions = $enrollment->status === 'active'
        && (can_route('enrollments.withdraw') || can_route('enrollments.transfer') || can_route('enrollments.correct-batch'));
@endphp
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
            <div class="finance-row"><span>{{ $enrollment->admission_fee > 0 ? 'Level fee' : 'Agreed fee' }}</span><strong>{{ currency_format($enrollment->total_fee) }}</strong></div>
            @if($enrollment->admission_fee > 0)
                <div class="finance-row"><span>Admission fee</span><strong>{{ currency_format($enrollment->admission_fee) }}</strong></div>
            @endif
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

<div @class(['tw:grid tw:grid-cols-1 tw:gap-5', 'tw:xl:grid-cols-3' => $showActions])>
    <section @class(['panel', 'tw:xl:col-span-2' => $showActions]) aria-labelledby="payments-heading">
        <div class="panel-heading"><h2 id="payments-heading">Payments</h2></div>
        <div class="table-responsive"><table class="table list-table">
            <thead><tr><th scope="col">Receipt</th><th scope="col">Date</th><th scope="col">Method</th><th scope="col" class="num">Amount</th><th scope="col">Status</th></tr></thead>
            <tbody>
            @forelse($enrollment->payments->sortByDesc('id') as $payment)
                <tr>
                    <td>@if(can_route('payments.show'))<a href="{{ route('payments.show', $payment) }}">{{ $payment->receipt_number }}</a>@else{{ $payment->receipt_number }}@endif</td>
                    <td>{{ $payment->paid_at?->format('d M Y') ?? '—' }}</td>
                    <td>{{ ucfirst($payment->method) }}</td>
                    <td class="num">{{ currency_format($payment->amount) }}
                        @if($payment->admission_fee_amount > 0)
                            <span class="cell-sub">Admission {{ currency_format($payment->admission_fee_amount) }} / Level {{ currency_format($payment->level_fee_amount) }}</span>
                        @endif
                    </td>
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
