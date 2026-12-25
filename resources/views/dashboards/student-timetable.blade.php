@extends('layouts.admin')
@section('title', 'My Timetable')
@section('content')
<div class="page-heading"><div><div class="eyebrow">YOUR WORKSPACE</div><h1><i class="fas fa-calendar-week me-2 text-primary" aria-hidden="true"></i>My Timetable</h1><p class="page-subtitle">Your weekly class days and times. Join live classes under Upcoming classes.</p></div><span class="status-pill">{{ now()->format('d M Y') }}</span></div>

<section class="panel tw:mb-6" aria-labelledby="weekly-heading">
    <div class="panel-heading"><h2 id="weekly-heading">Weekly classes</h2></div>
    <ul class="list-group list-group-flush">
        @forelse($batches as $batch)
            @php
                $sched = $batch->orderedSchedules();
                $online = in_array($batch->meeting_platform, ['zoom', 'google_meet'], true);
                $platform = $batch->isOnline() ? 'Online' : 'In person';
            @endphp
            <li class="list-group-item">
                <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                    <div>
                        <strong>{{ $batch->course->name }} ({{ $batch->course->level }})</strong>
                        <span class="text-muted">· {{ $batch->name }}</span>
                        <div class="small text-muted">
                            <i class="fas {{ $online ? 'fa-video' : 'fa-building' }} me-1" aria-hidden="true"></i>{{ $platform }}
                            @if($batch->teacher) · {{ $batch->teacher->name }}@endif
                        </div>
                        @if($sched->isNotEmpty())
                            <ul class="profile-facts mb-0 mt-2">
                                @foreach($sched as $s)
                                    <li><i class="fas fa-clock" aria-hidden="true"></i><div><small>{{ $s->weekdayLabel() }}</small>
                                        {{ \Illuminate\Support\Carbon::parse($s->getRawOriginal('start_time'))->format('h:i A') }} – {{ \Illuminate\Support\Carbon::parse($s->getRawOriginal('end_time'))->format('h:i A') }}</div></li>
                                @endforeach
                            </ul>
                        @else
                            <div class="small fst-italic text-muted mt-1">Class days not set yet — check Upcoming classes below.</div>
                        @endif
                    </div>
                </div>
            </li>
        @empty
            <li class="list-group-item text-muted">You have no active classes right now.</li>
        @endforelse
    </ul>
</section>

@include('dashboards.student-session-list')
@endsection
