@php
    $state = app(\App\Services\AdmissionEditService::class)->state($enrollment);
    $retry = old('edit_key') === $state['key'];
    $editableRows = collect($state['schedule'])->where('editable', true);
    $editableTotal = $editableRows->sum(fn ($item) => \App\Support\Money::minor($item['amount']));
    $back = \App\Support\EnrollmentLink::detail($enrollment).'#admission-details';
@endphp
<div class="tw:grid tw:grid-cols-1 tw:gap-5 tw:xl:grid-cols-3">
    <section class="panel tw:xl:col-span-2">
        <div class="panel-heading"><h2>Edit Admission</h2><a href="{{ $back }}">Back to admission</a></div>
        <form class="pad-panel-sm" method="post" action="{{ route('enrollments.update-admission', [$person, $enrollment]) }}">
            @csrf @method('PATCH')
            <input type="hidden" name="edit_key" value="{{ $state['key'] }}">
            @if($errors->hasAny(['admission', 'admission_date', 'schedule', 'schedule.*', 'edit_reason']))
                <div class="alert alert-danger">{{ $errors->first() }} <a href="{{ request()->fullUrl() }}#admission-details">Reload saved values</a></div>
            @endif
            <label for="admission_date" class="form-label">Admission date</label>
            <input class="form-control" type="date" name="admission_date" id="admission_date" max="{{ today()->toDateString() }}"
                   value="{{ $retry && $state['dateEditable'] ? old('admission_date', $state['date']) : $state['date'] }}" @readonly(! $state['dateEditable']) required>
            @unless($state['dateEditable'])<p class="form-text">Date locked by payment, transfer or academic history.</p>@endunless
            <h3 class="h6 mt-4">Installment schedule</h3>
            @if($editableRows->isNotEmpty())
                <p class="form-text">Keep editable installments at {{ currency_format(\App\Support\Money::decimal($editableTotal)) }} in total. Use Edit discount to change the fee.</p>
            @endif
            @foreach($state['schedule'] as $id => $item)
                <div class="row g-2 mb-3">
                    <div class="col-sm-6">
                        <label class="form-label" for="due-{{ $id }}">Due date {{ $loop->iteration }}</label>
                        <input type="date" class="form-control" id="due-{{ $id }}" name="schedule[{{ $id }}][due_date]" value="{{ $retry && $item['editable'] ? old('schedule.'.$id.'.due_date', $item['due_date']) : $item['due_date'] }}" @disabled(! $item['editable']) required>
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label" for="amount-{{ $id }}">Amount {{ $loop->iteration }} @unless($item['editable'])(locked)@endunless</label>
                        <input type="number" class="form-control" min="0.01" step="0.01" max="99999999.99" id="amount-{{ $id }}" name="schedule[{{ $id }}][amount]" value="{{ $retry && $item['editable'] ? old('schedule.'.$id.'.amount', $item['amount']) : $item['amount'] }}" @disabled(! $item['editable']) required>
                    </div>
                </div>
            @endforeach
            @if($state['dateEditable'] || $editableRows->isNotEmpty())
                <label for="edit_reason" class="form-label required">Reason for change</label>
                <input class="form-control mb-3" id="edit_reason" name="edit_reason" value="{{ $retry ? old('edit_reason') : '' }}" minlength="5" maxlength="500" required>
                <button class="btn btn-primary">Save date and installments</button>
            @else
                <p class="form-text">No unpaid installments are available to edit.</p>
            @endif
        </form>
    </section>
    <section class="panel">
        <div class="panel-heading"><h2>Batch and discount</h2></div>
        <div class="pad-panel-sm">
            <p>Current batch <strong>{{ $enrollment->batch->name }}</strong></p>
            <p class="form-text">Each form saves separately. Save your date and installment changes first.</p>
            @if($state['dateEditable'] && $transferBatches->isNotEmpty())
                @include('admin.people.correct-batch')
            @else
                <p class="form-text">Correction requires an available same-level batch and no payment or academic history.</p>
            @endif
            @if(can_route('enrollments.transfer'))
                <a href="{{ \App\Support\EnrollmentLink::detail($enrollment) }}#transfer-batch">Transfer batch</a>
            @endif
            @include('admin.people.discount')
        </div>
    </section>
</div>
