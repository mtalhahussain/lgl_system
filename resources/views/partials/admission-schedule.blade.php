        @php($manualSchedule = old('multi_level') ? in_array(old('plan_payment_mode'), ['per_level', 'package'], true) : old('fee_payment_mode') === 'installments')
        <div id="schedule_rows" class="mt-3" @if(!$manualSchedule) hidden @endif>
            <h3 class="h5">Custom installment amounts and dates</h3>
            @error('schedule')<p class="text-danger">{{ $message }}</p>@enderror
            <p class="form-section-note">Fill at least two rows (up to 12). Choose each due date yourself. Amounts must add up to the level fee after discount (for a multi-level plan: the first level's share, or the whole package price for Full package installments). Dates may fall in the same month. Any admission fee is collected separately.</p>
            @for($index = 0; $index < 12; $index++)
                <div class="row g-3 mb-2">
                    <div class="col-md-6"><label class="form-label" for="amount_{{ $index }}">Installment {{ $index + 1 }} amount</label><input class="form-control" id="amount_{{ $index }}" name="schedule[{{ $index }}][amount]" type="number" min="0" step="0.01" value="{{ old('schedule.'.$index.'.amount') }}" @disabled(!$manualSchedule)></div>
                    <div class="col-md-6"><label class="form-label" for="date_{{ $index }}">Due date</label><input class="form-control" id="date_{{ $index }}" name="schedule[{{ $index }}][due_date]" type="date" value="{{ old('schedule.'.$index.'.due_date') }}" @disabled(!$manualSchedule)></div>
                </div>
                    @error("schedule.$index.amount")<p class="text-danger">{{ $message }}</p>@enderror
                    @error("schedule.$index.due_date")<p class="text-danger">{{ $message }}</p>@enderror
            @endfor
            <output class="d-block fw-semibold" data-schedule-total data-currency="{{ \App\Models\Setting::get('currency_code', 'PKR') }}" hidden></output>
        </div>
<template data-page-module="partials-admission-schedule"></template>

