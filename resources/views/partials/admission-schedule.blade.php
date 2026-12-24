        @php($manualSchedule = old('multi_level') ? in_array(old('plan_payment_mode'), ['per_level', 'package'], true) : old('fee_payment_mode') === 'installments')
        <div id="schedule_rows" class="mt-3" @if(!$manualSchedule) hidden @endif>
            <h3 class="h5">Custom installment amounts and dates</h3>
            @error('schedule')<p class="text-danger">{{ $message }}</p>@enderror
            <p class="form-section-note">Fill at least two rows; use + to add more (up to 12) and − to remove one. Choose each due date yourself. Amounts must add up to the level fee after discount (for a multi-level plan: the first level's share, or the whole package price for Full package installments). Dates may fall in the same month. Any admission fee is collected separately.</p>
            @include('partials.installment-rows', ['amountId' => 'amount_', 'dateId' => 'date_', 'wide' => true, 'disabled' => ! $manualSchedule,
                'values' => is_array(old('schedule')) ? array_values(array_filter(old('schedule'), 'is_array')) : []])
        </div>
<template data-page-module="partials-admission-schedule"></template>

