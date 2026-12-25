<section class="panel" id="student-online-sessions" data-online-refresh aria-labelledby="upcoming-heading">
    <div class="panel-heading"><h2 id="upcoming-heading">Upcoming classes</h2></div>
    <ul class="list-group list-group-flush">
        @forelse($sessions as $session)
            <li class="list-group-item d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div>
                    <strong>{{ $session->session_date->format('D, d M Y') }}</strong>
                    · {{ \Illuminate\Support\Carbon::parse($session->getRawOriginal('start_time'))->format('h:i A') }} – {{ \Illuminate\Support\Carbon::parse($session->getRawOriginal('end_time'))->format('h:i A') }}
                    <div class="small text-muted">{{ $session->batch->name }} — {{ $session->topic }}</div>
                </div>
                @if($session->isOnline())
                    <div class="ms-auto d-flex flex-wrap align-items-center justify-content-end gap-2 text-end">
                        @php($state = $session->selfJoinState())
                        @if($state['open'])
                            <form method="POST" action="{{ route('student.session.join', $session) }}" class="m-0" target="_blank" rel="noopener noreferrer">@csrf
                                <button type="submit" class="btn btn-sm btn-primary">Join Class</button>
                            </form>
                            <span class="badge bg-success">Live — started {{ $session->teaching_started_at?->format('h:i A') }}</span>
                        @else
                            <span @class([
                                'badge text-wrap bg-warning text-dark' => ($state['reason'] ?? null) === 'waiting',
                                'badge text-wrap bg-danger' => ($state['reason'] ?? null) === 'ended',
                                'cell-sub' => !isset($state['reason']),
                            ])>{{ $state['message'] }}</span>
                            @if($session->teaching_recorded_at)
                                <time class="small text-muted text-nowrap" datetime="{{ $session->teaching_recorded_at->toIso8601String() }}">{{ $session->teaching_recorded_at->format('d M, h:i A') }}</time>
                            @endif
                        @endif
                    </div>
                @endif
            </li>
        @empty
            <li class="list-group-item text-muted">No upcoming classes scheduled yet.</li>
        @endforelse
    </ul>
</section>
<p class="form-text" data-online-refresh-message aria-live="polite">Class status updates every 10 seconds. The teacher ends the class from the portal.</p>
<template data-page-module="online-class-status"></template>
