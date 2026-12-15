@if(can_route('enrollments.discount') && $enrollment->status !== 'transferred' && ! $enrollment->enrollment_package_id)
    <details class="mt-3 d-print-none" @if(($editingAdmission ?? false) || $errors->hasAny(['discount_amount', 'reason', 'refund_method', 'submission_key'])) open @endif>
        <summary class="fw-semibold summary-sm"><i class="fas fa-tag me-1" aria-hidden="true"></i>Edit discount</summary>
        <form class="mt-3" method="post" action="{{ route('enrollments.discount', $enrollment) }}" data-confirm="Change the discount? The difference is applied to unpaid installments."
            data-discount-preview data-admission="{{ \App\Support\Money::minor($enrollment->admission_fee) }}" data-admission-due="{{ $enrollment->admissionDueMinor() }}" data-gross="{{ \App\Support\Money::minor($enrollment->total_fee) }}" data-discount="{{ \App\Support\Money::minor($enrollment->discount_amount) }}"
            data-kept="{{ \App\Support\Money::minor($enrollment->net_paid) }}"
            data-currency-symbol="{{ setting('currency_symbol', 'Rs.') }}" data-currency-position="{{ setting('currency_position', 'before') }}" data-currency-decimals="{{ setting('currency_decimals', 2) }}">
            @csrf @method('PATCH')
            <label class="form-label" for="discount_amount">Discount amount</label>
            <input class="form-control mb-2 @error('discount_amount') is-invalid @enderror" id="discount_amount" name="discount_amount" type="number" min="0" max="99999999.99" step="0.01" value="{{ old('discount_amount', $enrollment->discount_amount) }}" required>
            @error('discount_amount')<div class="invalid-feedback d-block mb-2">{{ $message }}</div>@enderror
            <p class="form-text mt-0 mb-2">This is the new <strong>total</strong> discount, not an extra one.</p>
            <div class="discount-preview mb-3" data-preview role="status" aria-live="polite" hidden></div>
            <label class="form-label" for="discount_reason">Reason</label>
            <input class="form-control mb-2 @error('reason') is-invalid @enderror" id="discount_reason" name="reason" minlength="5" maxlength="1000" value="{{ old('reason') }}" required>
            @error('reason')<div class="invalid-feedback d-block mb-2">{{ $message }}</div>@enderror
            <p class="form-text">Of {{ currency_format($enrollment->total_fee) }}. Paid installments stay unchanged; the difference moves through the latest unpaid ones.</p>
            @if(\App\Support\Money::minor($enrollment->net_paid) > 0)
                <fieldset class="border rounded p-3 mb-3" data-refund-section>
                    <legend class="float-none w-auto px-1 mb-1 legend-sm">Refund (only if needed)</legend>
                    <p class="form-text mt-0">Fill this in when the new net fee is below the {{ currency_format($enrollment->net_paid) }} already paid; the difference is recorded as a refund with a slip.</p>
                    <input type="hidden" name="submission_key" value="{{ old('submission_key', (string) \Illuminate\Support\Str::uuid()) }}">
                    <label class="form-label" for="refund_method">Refunded by</label>
                    <select class="form-select mb-2 @error('refund_method') is-invalid @enderror" id="refund_method" name="refund_method">
                        <option value="">No refund</option>
                        @foreach(\App\Services\PaymentService::REFUND_METHODS as $method => $label)<option value="{{ $method }}" @selected(old('refund_method') === $method)>{{ $label }}</option>@endforeach
                    </select>
                    @error('refund_method')<div class="invalid-feedback d-block mb-2">{{ $message }}</div>@enderror
                    <label class="form-label" for="refund_reference">Refund reference</label>
                    <input class="form-control" id="refund_reference" name="refund_reference" maxlength="255" value="{{ old('refund_reference') }}" placeholder="Cheque or transaction number">
                </fieldset>
            @endif
            <button class="btn btn-outline-primary w-100">Update discount</button>
        </form>
    </details>
@endif
