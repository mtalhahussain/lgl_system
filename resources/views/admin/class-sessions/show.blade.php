@extends('layouts.admin')
@section('title', $classSession->topic)
@section('content')
@php
    $records = $classSession->attendances->sortBy(fn ($record) => $record->student?->name);
    $counts = $records->countBy('status');
    $meeting = $classSession->meeting_link ?: $classSession->batch->meeting_link;
    $cancelled = $classSession->status === 'cancelled';
    $onlineStatus = $cancelled ? 'cancelled' : ($classSession->teaching_status || ($classSession->status === 'completed' && !$classSession->teaching_started_at) ? 'completed' : ($classSession->teaching_started_at ? 'ongoing' : 'scheduled'));
@endphp
<div id="online-class-header" data-online-refresh>
<x-show.hero icon="fa-chalkboard" :eyebrow="'Class session · '.$classSession->batch->name" :title="$classSession->topic" :status="$classSession->teaching_status === 'missed' ? 'missed' : ($classSession->isOnline() ? $onlineStatus : $classSession->status)">
    <x-slot:meta>
        <span><i class="fas fa-calendar" aria-hidden="true"></i>{{ $classSession->session_date->format('D, d M Y') }}</span>
        <span><i class="fas fa-clock" aria-hidden="true"></i>{{ $classSession->start_time?->format('h:i A') }}–{{ $classSession->end_time?->format('h:i A') }}</span>
        @if($classSession->batch->teacher)<span><i class="fas fa-chalkboard-teacher" aria-hidden="true"></i>{{ $classSession->batch->teacher->name }}</span>@endif
    </x-slot:meta>
    @if($meeting && ! $cancelled && (!$classSession->isOnline() || ($classSession->teaching_started_at && !$classSession->teaching_status)))
        <a class="btn btn-success" href="{{ $meeting }}" target="_blank" rel="noopener noreferrer"><i class="fas fa-video me-1" aria-hidden="true"></i>Join class</a>
    @endif
    @unless($cancelled)
        <a class="btn btn-primary" href="{{ route('class-sessions.attendance', $classSession) }}"><i class="fas fa-clipboard-check me-1" aria-hidden="true"></i>Mark attendance</a>
        @if(!$classSession->teaching_status && !$classSession->makeup_for_id) @if(can_route('class-sessions.edit'))<a class="btn btn-outline-primary" href="{{ route('class-sessions.edit', $classSession) }}"><i class="fas fa-pen me-1" aria-hidden="true"></i>Edit</a>@endif @endif
    @endunless
    <a class="btn btn-outline-secondary" href="{{ route('batches.show', $classSession->batch) }}"><i class="fas fa-layer-group me-1" aria-hidden="true"></i>Batch</a>
</x-show.hero>
</div>

<section class="panel mb-4" aria-labelledby="teaching-heading">
    <div class="panel-heading"><h2 id="teaching-heading">Teaching record · {{ $classSession->teachingLabel() }}</h2></div>
    <div class="form-section">
        <p class="form-section-note">Teacher confirmation is separate from student attendance. This is a self-reported class record for online and in-person teaching.</p>
        @if($classSession->batch->meeting_platform === 'in_person')
            <p class="small text-muted">Assigned teacher's machine punches for this date: {{ $teacherPunches->count() }}.
                @if($teacherPunches->isNotEmpty())First {{ $teacherPunches->first()->punched_at->format('h:i A') }}, last {{ $teacherPunches->last()->punched_at->format('h:i A') }}.@endif
                Presence at the institute does not confirm this specific class was taken.
            </p>
        @endif
        @if($classSession->teaching_recorded_at)
            <p class="small">Recorded by <strong>{{ $classSession->teachingRecorder?->name ?? 'Recorded user' }}</strong> on {{ $classSession->teaching_recorded_at->format('d M Y h:i A') }}.</p>
        @endif
        @if($classSession->teaching_started_at)<p class="small">Start recorded: {{ $classSession->teaching_started_at->format('d M Y h:i A') }}</p>@endif
        @if($classSession->teaching_reason)<p class="small">Reason: {{ $classSession->teaching_reason }}</p>@endif
        @if($classSession->makeupFor)
            <p class="small"><a href="{{ route('class-sessions.show', $classSession->makeupFor) }}">Original missed class: {{ $classSession->makeupFor->session_date->format('d M Y') }} · {{ $classSession->makeupFor->topic }}</a></p>
            @if(!$classSession->teaching_status && !$cancelled)<p class="form-section-note">To change this makeup date, cancel this class below, then schedule a replacement from the original missed class.</p>@endif
        @endif
        @foreach($classSession->makeupClasses as $makeup)
            <p class="small"><a href="{{ route('class-sessions.show', $makeup) }}">Makeup: {{ $makeup->session_date->format('d M Y') }} {{ $makeup->start_time?->format('h:i A') }}</a> · {{ $makeup->teachingLabel() }}</p>
        @endforeach
        <div id="online-teaching-actions" data-online-refresh>
            @if($classSession->isOnline())
                <p class="fw-semibold">{{ $cancelled ? 'Class cancelled' : ($onlineStatus === 'completed' ? 'Class ended' : ($classSession->teaching_started_at ? 'Class is live' : 'Waiting to start')) }}</p>
                @if($classSession->teaching_started_at)<p>Actual start: {{ $classSession->teaching_started_at->format('d M h:i A') }}</p>@endif
                @if($classSession->teaching_recorded_at)<p>Actual end: {{ $classSession->teaching_recorded_at->format('d M h:i A') }}</p>@endif
                @if($meeting && $classSession->teaching_started_at && !$classSession->teaching_status && !$cancelled)
                    <a class="btn btn-success mb-2" href="{{ $meeting }}" target="_blank" rel="noopener noreferrer">Open meeting</a>
                @endif
                <p class="form-text">You can start early today and finish after the scheduled time. Use End class here when finished, and end the meeting for everyone in your meeting app.</p>
            @endif
            @if(!$classSession->teaching_status && !$cancelled && $classSession->batch->status !== 'cancelled' && $classSession->session_date->lte(today()))
                <div class="d-flex flex-wrap gap-2">
                    @unless($classSession->teaching_started_at)
                        @if(can_route('class-sessions.start'))<form method="post" action="{{ route('class-sessions.start', $classSession) }}" @if($classSession->isOnline()) target="_blank" rel="noopener noreferrer" @endif>@csrf<button class="btn btn-outline-primary">Start class</button></form>@endif
                    @endunless
                    @if(can_route('class-sessions.end'))<form method="post" action="{{ route('class-sessions.end', $classSession) }}" data-confirm="End this class and record it as taken?{{ $classSession->isOnline() && $classSession->teaching_started_at ? ' Students who have not joined will be marked Absent.' : '' }}">@csrf<button class="btn btn-primary">{{ $classSession->isOnline() ? 'End class' : 'Class taken' }}</button></form>@endif
                </div>
            @endif
        </div>
        @if(!$classSession->teaching_status && !$cancelled && $classSession->batch->status !== 'cancelled' && $classSession->session_date->lte(today()))
            @unless($records->isNotEmpty())
                <details class="mt-3"><summary class="fw-semibold">Class missed / teacher on leave</summary>
                    @if(can_route('class-sessions.missed'))<form method="post" class="mt-3" action="{{ route('class-sessions.missed', $classSession) }}">
                        @csrf
                        <label class="form-label" for="missed-reason">Reason</label>
                        <textarea class="form-control mb-2" id="missed-reason" name="reason" minlength="5" maxlength="1000" required placeholder="e.g. Teacher on leave">{{ old('reason') }}</textarea>
                        <button class="btn btn-outline-danger">Record missed class</button>
                    </form>@endif
                </details>
            @endunless
        @endif
        @if($classSession->teaching_status === 'missed' && !$classSession->makeup_for_id && !$classSession->makeupClasses->contains(fn ($class) => $class->status !== 'cancelled' || $class->teaching_status === 'taken'))
            @if(can_route('class-sessions.create'))<a class="btn btn-primary" href="{{ route('class-sessions.create', ['makeup_for_id' => $classSession->id]) }}">Schedule linked makeup</a>@endif
        @endif
    </div>
</section>

<x-list.kpis :items="[
    ['label' => 'Present', 'value' => $counts['present'] ?? 0, 'icon' => 'fa-user-check'],
    ['label' => 'Late', 'value' => $counts['late'] ?? 0, 'icon' => 'fa-user-clock'],
    ['label' => 'Absent', 'value' => $counts['absent'] ?? 0, 'icon' => 'fa-user-xmark'],
    ['label' => 'Excused', 'value' => $counts['excused'] ?? 0, 'icon' => 'fa-user-shield'],
]" />

<div class="tw:grid tw:grid-cols-1 tw:gap-5 tw:xl:grid-cols-3">
    <section class="panel tw:xl:col-span-2" aria-labelledby="attendance-heading">
        <div class="panel-heading"><h2 id="attendance-heading">Attendance</h2><span class="page-subtitle">{{ $records->count() }} marked</span></div>
        <div class="table-responsive"><table class="table list-table">
            <thead><tr><th scope="col">Student</th><th scope="col">Status</th><th scope="col">Notes</th></tr></thead>
            <tbody>
            @forelse($records as $record)
                <tr>
                    <td><div class="person-cell"><span class="user-avatar" aria-hidden="true">{{ mb_substr($record->student->name, 0, 1) }}</span><div><strong>{{ $record->student->name }}</strong><span class="cell-sub">{{ $record->student->student_id }}</span></div></div></td>
                    <td><x-list.status :value="$record->status" />@if($record?->auto_marked)<span class="cell-sub"><i class="fas fa-fingerprint" aria-hidden="true"></i> Machine {{ $record->check_in_time?->format('h:i A') }}</span>@endif @if($record->status === 'absent' && $record->source === \App\Models\Attendance::SOURCE_AUTO_ONLINE_END)<span class="cell-sub">Did not join</span>@endif</td>
                    <td class="cell-sub">{{ $record->notes ?: '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="3" class="empty-state">No attendance marked yet.@unless($cancelled) <a href="{{ route('class-sessions.attendance', $classSession) }}">Mark it now</a>.@endunless</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
    <div class="tw:flex tw:flex-col tw:gap-5">
        <section class="panel" aria-labelledby="details-heading">
            <div class="panel-heading"><h2 id="details-heading">Details</h2></div>
            <div class="pad-panel-body">
                <div class="finance-row"><span>Level</span><strong>{{ $classSession->batch->course?->name }}</strong></div>
                <div class="finance-row"><span>Batch</span><strong>{{ $classSession->batch->name }}</strong></div>
                @if($classSession->description)<p class="mt-3 mb-0 text-pre-line-sm">{{ $classSession->description }}</p>@endif
            </div>
        </section>
        @if(!$cancelled && !$classSession->teaching_status)
            <details class="panel d-print-none pad-panel-sm">
                <summary class="fw-semibold cursor-pointer">Cancel this session</summary>
                @if(can_route('class-sessions.destroy'))<form class="mt-3" method="post" action="{{ route('class-sessions.destroy', $classSession) }}" data-confirm="Cancel this session? Attendance history will be preserved.">
                    @csrf @method('DELETE')
                    <p class="form-text">Attendance already marked stays on record.</p>
                    <button class="btn btn-outline-danger">Cancel session</button>
                </form>@endif
            </details>
        @endif
    </div>
</div>
<p class="form-text" data-online-refresh-message aria-live="polite">Class status updates every 10 seconds.</p>
<template data-page-module="online-class-status"></template>
@endsection
