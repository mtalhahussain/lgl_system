@extends('layouts.admin')
@section('title', $batch ? 'Edit Batch' : 'Add Batch')
@section('content')
<x-list.header icon="fa-layer-group" :title="$batch ? 'Edit Batch' : 'Add Batch'" eyebrow="Academics" :subtitle="$batch ? $batch->name : 'Level, teacher, dates and class delivery'" />
<form method="post" class="panel form-panel" action="{{ $batch ? route('batches.update', $batch) : route('batches.store') }}">
    @csrf
    @if($batch) @method('PUT') @endif
    <div class="form-section">
        <h2 class="form-section-title">Batch</h2>
        <div class="row g-3">
            <div class="col-md-4">
                @php
                    $nextBatchNumber = $batch ? $batch->id : (int) \App\Models\Batch::max('id') + 1;
                    $previewStart = old('start_date', today()->toDateString());
                    $previewStart = \Illuminate\Support\Facades\Validator::make(['date' => $previewStart], ['date' => 'required|date_format:Y-m-d'])->passes() ? $previewStart : today()->toDateString();
                @endphp
                <label class="form-label" for="name">Batch name (automatic)</label>
                <input class="form-control" id="name" name="name" value="{{ $batch ? $batch->name : \App\Models\Batch::automaticName($nextBatchNumber, $previewStart) }}" readonly aria-describedby="batch-name-help" @if(!$batch) data-auto-batch-number="{{ $nextBatchNumber }}" @endif>
                <div class="form-text" id="batch-name-help">{{ $batch ? 'Saved batch name is retained.' : 'Assigned on save using the batch number and start month.' }}</div>
            </div>
            <input type="hidden" name="status" value="{{ $batch?->status === 'cancelled' ? 'cancelled' : 'auto' }}">
            @foreach(['course_id' => ['Level', $courses], 'teacher_id' => ['Teacher', $teachers]] as $field => [$label, $options])
                <div class="col-md-4">
                    @php $optionalTeacher = $field === 'teacher_id' && ! $batch?->teacher_id; @endphp
                    <label class="form-label {{ $optionalTeacher ? '' : 'required' }}" for="{{ $field }}">{{ $label }}</label>
                    <select class="form-select" id="{{ $field }}" name="{{ $field }}" @required(! $optionalTeacher)>
                        @if($optionalTeacher)<option value="">Not assigned</option>@endif
                        @foreach($options as $option)
                            <option value="{{ $option->id }}" @selected(old($field, $batch?->$field ?? request($field)) == $option->id)>{{ $option->name }}@if($field === 'course_id' && $option->level) ({{ $option->level }})@endif</option>
                        @endforeach
                    </select>
                    @if($optionalTeacher)<div class="form-text">Classes are scheduled when you assign a teacher.</div>@endif
                </div>
            @endforeach
            @if($batch?->teacher_id && $batch->status === 'ongoing')
                <input type="hidden" name="original_teacher_id" value="{{ $batch->teacher_id }}">
                <fieldset class="col-12" data-handover="{{ $batch->teacher_id }}" hidden disabled>
                    @include('partials.teacher-handover', ['earliest' => $batch->start_date->toDateString(), 'bulk' => false])
                </fieldset>
            @endif
        </div>
    </div>
    <div class="form-section">
        <h2 class="form-section-title">Dates and capacity</h2>
        <div class="row g-3">
            @foreach(['start_date' => 'Start date', 'end_date' => 'End date'] as $field => $label)
                <div class="col-md-4">
                    <label class="form-label required" for="{{ $field }}">{{ $label }}</label>
                    <input class="form-control" type="date" id="{{ $field }}" name="{{ $field }}" value="{{ old($field, $batch?->$field?->format('Y-m-d')) }}" @if($field === 'end_date') min="{{ old('start_date', $batch?->start_date?->format('Y-m-d')) }}" @endif required>
                    @error($field)<div class="text-danger small">{{ $message }}</div>@enderror
                    @if($field === 'end_date')<div class="form-text">Required for every batch. Must be on or after the start date; regular classes are scheduled through this date.</div>@endif
                </div>
            @endforeach
            <div class="col-md-4">
                <label class="form-label required" for="max_students">Capacity</label>
                <input class="form-control" id="max_students" name="max_students" type="number" min="1" max="500" value="{{ old('max_students', $batch?->max_students ?? 20) }}" required>
            </div>
        </div>
    </div>
    <div class="form-section">
        <h2 class="form-section-title">Class delivery</h2>
        <div class="row g-3">
            <div class="col-12">
                @php
                    $delivery = old('meeting_platform', $batch?->meeting_platform ?? 'in_person');
                    $onlinePlatform = in_array($delivery, ['zoom', 'google_meet'], true) ? $delivery : (in_array($batch?->meeting_platform, ['zoom', 'google_meet'], true) ? $batch->meeting_platform : 'zoom');
                @endphp
                <fieldset>
                    <legend class="visually-hidden">Delivery</legend>
                    <div class="d-flex flex-wrap gap-4">
                        <div class="form-check">
                            <input class="form-check-input cursor-pointer" type="radio" name="meeting_platform" id="delivery_in_person" value="in_person" @checked($delivery === 'in_person') required>
                            <label class="form-check-label cursor-pointer" for="delivery_in_person">In person</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input cursor-pointer" type="radio" name="meeting_platform" id="delivery_online" value="{{ $onlinePlatform }}" @checked(in_array($delivery, ['zoom', 'google_meet'], true)) required>
                            <label class="form-check-label cursor-pointer" for="delivery_online">Online</label>
                        </div>
                    </div>
                </fieldset>
            </div>
            <div class="col-12">
                <label class="form-label" for="notes">Notes</label>
                <textarea class="form-control" id="notes" name="notes" rows="4">{{ old('notes', $batch?->notes) }}</textarea>
            </div>
        </div>
    </div>
    <div class="form-section">
        <h2 class="form-section-title required">Class schedule</h2>
        <div class="form-text mb-2">Choose at least one day and time. Classes are scheduled automatically.</div>
        @php
            $weekdays = \App\Models\BatchSchedule::WEEKDAYS;
            $scheduleRows = old('schedule', ($batch?->schedules ?? collect())->map(fn ($s) => [
                'weekday' => $s->weekday,
                'start' => \Illuminate\Support\Carbon::parse($s->getRawOriginal('start_time'))->format('H:i'),
                'end' => \Illuminate\Support\Carbon::parse($s->getRawOriginal('end_time'))->format('H:i'),
            ])->values()->all());
            if (! $scheduleRows) $scheduleRows = [['weekday' => 'mon', 'start' => '', 'end' => '']];
        @endphp
        @error('schedule')<div class="text-danger small py-2">{{ $message }}</div>@enderror
        <div id="schedule-rows">
            @foreach($scheduleRows as $i => $row)
                <div class="row g-2 schedule-row align-items-end mb-2">
                    <div class="col-5 col-sm-4">
                        <label class="form-label">Day</label>
                        <select class="form-select" name="schedule[{{ $i }}][weekday]" required data-native>
                            @foreach($weekdays as $value => $label)
                                <option value="{{ $value }}" @selected(($row['weekday'] ?? '') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-3 col-sm-3">
                        <label class="form-label">Start</label>
                        <input class="form-control" type="time" name="schedule[{{ $i }}][start]" required value="{{ $row['start'] ?? '' }}">
                    </div>
                    <div class="col-3 col-sm-3">
                        <label class="form-label">End</label>
                        <input class="form-control" type="time" name="schedule[{{ $i }}][end]" required value="{{ $row['end'] ?? '' }}">
                    </div>
                    <div class="col-1 col-sm-2">
                        <button type="button" class="btn btn-outline-danger schedule-remove" aria-label="Remove class day">&times;</button>
                    </div>
                </div>
            @endforeach
        </div>
        <template id="schedule-template">
            <div class="row g-2 schedule-row align-items-end mb-2">
                <div class="col-5 col-sm-4">
                    <label class="form-label">Day</label>
                    <select class="form-select" name="schedule[__i__][weekday]" required data-native>
                        @foreach($weekdays as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                    </select>
                </div>
                <div class="col-3 col-sm-3">
                    <label class="form-label">Start</label>
                    <input class="form-control" type="time" name="schedule[__i__][start]" required>
                </div>
                <div class="col-3 col-sm-3">
                    <label class="form-label">End</label>
                    <input class="form-control" type="time" name="schedule[__i__][end]" required>
                </div>
                <div class="col-1 col-sm-2">
                    <button type="button" class="btn btn-outline-danger schedule-remove" aria-label="Remove class day">&times;</button>
                </div>
            </div>
        </template>
        <button type="button" class="btn btn-outline-primary btn-sm" id="schedule-add"><i class="fas fa-plus me-1"></i>Add class day</button>
    </div>
    <div class="form-actions">
        <a class="btn btn-outline-secondary" href="{{ route('batches.index') }}">Cancel</a>
        <button class="btn btn-primary">Save</button>
    </div>
</form>
@endsection
