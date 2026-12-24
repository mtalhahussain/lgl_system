{{-- Installment amount/date rows: two shown, "+" adds up to 12, "−" removes. Blank rows are ignored by the server.
    amountId, dateId: input id prefixes. Optional: values, required, min, disabled, wide, total (minor units the rows must add up to). --}}
@php
    $values ??= [];
    $shown = max(2, count($values));
@endphp
<div data-installment-rows>
    @for($i = 0; $i < 12; $i++)
        <div class="row g-2 mb-3 align-items-end" data-installment-row @if($i >= $shown) hidden @endif>
            <div @class(['col-12', 'col-md-5' => $wide ?? false])>
                <label class="form-label" for="{{ $amountId.$i }}">Installment <span data-installment-number>{{ $i + 1 }}</span> amount</label>
                <input class="form-control" id="{{ $amountId.$i }}" name="schedule[{{ $i }}][amount]" type="number" min="0" step="0.01" value="{{ $values[$i]['amount'] ?? '' }}" @required(($required ?? false) && $i < 2) @disabled($disabled ?? false)>
            </div>
            <div @class(['col', 'col-md-5' => $wide ?? false])>
                <label class="form-label" for="{{ $dateId.$i }}">Due date</label>
                <input class="form-control" id="{{ $dateId.$i }}" name="schedule[{{ $i }}][due_date]" type="date" @if($min ?? null) min="{{ $min }}" @endif value="{{ $values[$i]['due_date'] ?? '' }}" @required(($required ?? false) && $i < 2) @disabled($disabled ?? false)>
            </div>
            <div class="col-auto">
                <button class="btn btn-outline-danger" type="button" data-installment-remove aria-label="Remove installment {{ $i + 1 }}" title="Remove installment" @if($shown <= 2) hidden @endif>&minus;</button>
            </div>
            @error("schedule.$i.amount")<p class="col-12 text-danger mb-0">{{ $message }}</p>@enderror
            @error("schedule.$i.due_date")<p class="col-12 text-danger mb-0">{{ $message }}</p>@enderror
        </div>
    @endfor
    <button class="btn btn-outline-primary btn-sm mb-2" type="button" data-installment-add @if($shown >= 12) hidden @endif>+ Add installment</button>
    <output class="d-block fw-semibold mb-2" data-schedule-total data-currency="{{ \App\Models\Setting::get('currency_code', 'PKR') }}" @isset($total) data-schedule-required="{{ $total }}" @endisset hidden></output>
</div>
