@extends('layouts.admin')
@section('title', 'Payment Receipt')
@section('content')
@php
    $details = $payment->receipt_details ?? [];
    $level = $details['course_level'] ?? $payment->enrollment->batch?->course?->level;
    $courseLabel = ($details['course_name'] ?? '').($level ? ' ('.$level.')' : '');
    $currency = $details['currency_code'] ?? 'PKR';
    $isAdmin = auth()->user()->actsAsAdmin();
    $student = ($details['student_name'] ?? 'Historical details unavailable').(! empty($details['student_reference']) ? ' ('.$details['student_reference'].')' : '');
    $package = $payment->enrollment->packagePurchase;
    $packagePart = $package && in_array($payment->id, array_column($package->receipt_details['modules'], 'payment_id'), true);
    $savedSummary = isset($details['fee_summary']);
    $charge = $payment->enrollment_charge_id ? ($details['charge'] ?? ['label' => $payment->purpose, 'amount' => $payment->charge?->amount ?? $payment->amount,
        'paid' => $payment->amount, 'outstanding' => '0.00']) : null;
    $enrollment = $payment->enrollment;
    $summary = $details['fee_summary'] ?? [
        'total_fee' => $enrollment->total_fee,
        'discount' => $enrollment->discount_amount,
        'payable' => \App\Support\Money::decimal($enrollment->payableMinor()),
        'paid' => $enrollment->net_paid,
        'outstanding' => $enrollment->remaining_fee,
    ];
@endphp
<div class="doc-wrap payment-receipt">
    <div class="doc-actions d-print-none">
        @if($isAdmin)
            <a class="btn btn-outline-secondary" href="{{ route('fees.student', $payment->enrollment->student) }}"><i class="fas fa-arrow-left me-1" aria-hidden="true"></i>Student fees</a>
        @else
            <a class="btn btn-outline-secondary" href="{{ route('fees.student', auth()->user()) }}"><i class="fas fa-arrow-left me-1" aria-hidden="true"></i>My fees</a>
        @endif
        <button class="btn btn-primary ms-auto" type="button" data-print><i class="fas fa-print me-1" aria-hidden="true"></i>Print receipt</button>
    </div>
    @if($packagePart)
        <div class="alert alert-info">Module allocation of a multi-level package, not an additional payment. <a href="{{ route('enrollment-packages.show', $package) }}">Combined package receipt</a>. Reversing this allocation reverses all original module payments of the package together.</div>
    @endif
    <x-show.document :kind="$charge ? $charge['label'].' Receipt' : 'Fee Payment Receipt'" :number="$payment->receipt_number" :institute="$details['institute_name'] ?? null" :logo="\App\Support\PdfImage::receiptLogo()" :heading-right="true"
        :amount="$payment->amount" amount-label="Paid on this receipt" :currency="$currency" :date="$payment->paid_at?->format('d M Y, h:i A') ?? 'Historical date unavailable'" :reversal="$payment->reversal"
        :rows="['Branch' => isset($details['branch']['name']) ? collect([$details['branch']['name'], $details['branch']['address'] ?? null, $details['branch']['phone'] ?? null])->filter()->implode(' · ') : null, 'Received from' => $student, 'Level' => $courseLabel ?: null, 'Batch' => $details['batch_name'] ?? 'Historical details unavailable',
            'Method' => ucfirst($payment->method), 'Reference' => $payment->reference]">
        @if($charge)
        <div class="pad-receipt">
            <h2 class="h5 mb-1">{{ $charge['label'] }}</h2>
            <p class="small text-muted mb-0">Collected separately from the level fee and its installments. Figures as of this receipt.</p>
        </div>
        <dl class="doc-rows">
            <div><dt>Paid on this receipt</dt><dd><strong>{{ $currency }} {{ number_format($payment->amount, 2) }}</strong></dd></div>
            <div><dt>{{ $charge['label'] }}</dt><dd>{{ $currency }} {{ number_format($charge['amount'], 2) }}</dd></div>
            <div><dt>Total paid including this receipt</dt><dd>{{ $currency }} {{ number_format($charge['paid'], 2) }}</dd></div>
            <div><dt>Outstanding after this payment</dt><dd><strong class="{{ \App\Support\Money::minor($charge['outstanding']) > 0 ? 'text-danger' : 'text-success' }}">{{ $currency }} {{ number_format($charge['outstanding'], 2) }}</strong></dd></div>
        </dl>
        @else
        <div class="pad-receipt">
            <h2 class="h5 mb-1">{{ $savedSummary ? 'Your fee summary' : 'Current fee summary' }}</h2>
            <p class="small text-muted mb-0">{{ $savedSummary ? 'For this level, after the payment on this receipt.' : 'Latest account figures, not the balance when this older receipt was issued.' }} Paid totals exclude any refunded amount.</p>
        </div>
        <dl class="doc-rows">
            <div><dt>Paid on this receipt</dt><dd><strong>{{ $currency }} {{ number_format($payment->amount, 2) }}</strong></dd></div>
            <div><dt>Total course fee</dt><dd>{{ $currency }} {{ number_format($summary['total_fee'], 2) }}</dd></div>
            @if(\App\Support\Money::minor($summary['discount']) > 0)
                <div><dt>Discount given</dt><dd>{{ $currency }} {{ number_format($summary['discount'], 2) }}</dd></div>
            @endif
            @if($summary['discount'] > 0)
                <div><dt>Fee after discount</dt><dd><strong>{{ $currency }} {{ number_format($summary['payable'], 2) }}</strong></dd></div>
            @endif
            <div><dt>{{ $savedSummary ? 'Total paid including this receipt' : 'Total paid to date' }}</dt><dd>{{ $currency }} {{ number_format($summary['paid'], 2) }}</dd></div>
            <div><dt>{{ $savedSummary ? 'Outstanding after this payment' : 'Outstanding now' }}</dt><dd><strong class="{{ \App\Support\Money::minor($summary['outstanding']) > 0 ? 'text-danger' : 'text-success' }}">{{ $currency }} {{ number_format($summary['outstanding'], 2) }}</strong></dd></div>
        </dl>
        <div class="pad-receipt">
            <h2 class="h6 mb-2">Next payment</h2>
            @if(isset($details['remaining_dues']))
                @unless($savedSummary)<p class="small text-muted">The schedule below was saved when this receipt was issued. It may differ from the current summary above.</p>@endunless
                @if(count($details['remaining_dues']['installments']))
                    @php($nextDue = $details['remaining_dues']['installments'][0])
                    <p class="mb-2"><strong>Next unpaid installment:</strong> {{ $currency }} {{ number_format($nextDue['amount'], 2) }} &middot; {{ \Illuminate\Support\Carbon::parse($nextDue['due_date'])->format('d M Y') }} ({{ $nextDue['status'] }})</p>
                @else
                    <p class="mb-2">No remaining installments for this enrollment.</p>
                @endif
                <p class="small text-muted mb-0">Included in outstanding, not an extra charge. Figures as of this receipt.</p>
            @else
                <p class="small text-muted mb-0">A balance snapshot was not saved for this receipt. See the fee ledger for current dues.</p>
            @endif
        </div>
        @endif
    </x-show.document>
    @if(can_route('payments.reverse') && ! $payment->reversal && ! $payment->legacy_source)
        <details class="panel mt-4 d-print-none pad-panel-sm">
            <summary class="fw-semibold cursor-pointer">{{ $packagePart ? 'Reverse entire package payment' : 'Reverse this payment' }}</summary>
            @if(can_route('payments.reverse'))<form class="mt-3" method="post" action="{{ route('payments.reverse', $payment) }}" data-confirm="{{ $packagePart ? 'Reverse both package module payments and restore both outstanding balances?' : ($charge ? 'Reverse this payment and restore the outstanding charge?' : 'Reverse this payment and restore its outstanding balance?') }}">
                @csrf
                <label class="form-label" for="reason">Reversal reason</label>
                <input class="form-control mb-2" id="reason" name="reason" minlength="5" maxlength="1000" required>
                <p class="form-text">The receipt stays on record and {{ $charge ? 'the charge becomes' : 'the installments become' }} outstanding again.</p>
                <button class="btn btn-outline-danger">{{ $packagePart ? 'Reverse entire package payment' : 'Reverse payment' }}</button>
            </form>@endif
        </details>
    @endif
</div>
@endsection
