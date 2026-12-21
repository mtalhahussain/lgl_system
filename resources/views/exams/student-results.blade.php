@extends('layouts.admin')
@section('title', 'My Result')
@section('content')
<x-list.header icon="fa-square-poll-vertical" title="My Result" eyebrow="Academics" subtitle="Check exam dates and results. After the exam date, your result stays pending until your marks are recorded." />
<x-list.kpis :items="$kpis" />
<div class="panel mb-3">
    <x-list.toolbar :filters="$filters" search="Search exam name…" :per-page="false" />
</div>

@if($scheduledExams->isNotEmpty())
    <section class="panel mt-3">
        <div class="panel-heading"><h2>Exams</h2></div>
        <div class="table-responsive">
            <table class="table list-table mb-0">
                <thead><tr><th scope="col">Exam</th><th scope="col">Batch</th><th scope="col">Date</th><th scope="col">Status</th></tr></thead>
                <tbody>
                    @foreach($scheduledExams as $scheduledExam)
                        <tr>
                            <td>{{ $scheduledExam->name }}
                                <span class="cell-sub">{{ \App\Models\BatchExam::TYPES[$scheduledExam->type] ?? $scheduledExam->type }} &middot; {{ $scheduledExam->sections->pluck('name')->join(', ') }}</span>
                            </td>
                            <td>{{ $scheduledExam->batch->name }} <span class="cell-sub">{{ $scheduledExam->batch->course->name }} ({{ $scheduledExam->batch->course->level }})</span></td>
                            <td>{{ $scheduledExam->exam_date->format('d M Y') }}</td>
                            <td>
                                <span class="badge {{ match ($scheduledExam->student_status) {
                                    'upcoming' => 'bg-primary', 'today' => 'bg-warning text-dark', 'pending' => 'bg-warning-subtle text-dark',
                                } }}">{{ $statuses[$scheduledExam->student_status] }}</span>
                            </td>
                        </tr>
                        @if($scheduledExam->materials->isNotEmpty())
                            <tr><td colspan="4">@include('exams.files', ['files' => $scheduledExam->materials, 'manage' => false])</td></tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endif

@if(! empty($progress))
    @php $pct = fn ($value) => $value === null ? null : rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.').'%'; $passPercent = \App\Models\BatchExam::institutePassPercent(); @endphp
    <div class="panel-heading mt-3"><h2>My progress</h2></div>
    @foreach($progress as $row)
        <section class="panel mt-2 pad-compact">
            <div class="d-flex flex-wrap justify-content-between gap-2">
                <div>
                    <strong>{{ $row['batch']->name }}</strong>
                    <span class="cell-sub">Level {{ $row['batch']->course?->level }} &middot; {{ $row['graded'] }} {{ \Illuminate\Support\Str::plural('exam', $row['graded']) }} graded &middot; {{ $row['passed'] }} passed, {{ $row['failed'] }} failed{{ $row['marks_only'] ? ', '.$row['marks_only'].' marks only' : '' }}</span>
                </div>
                <div class="text-end"><span class="cell-sub">Overall average</span><strong class="fs-5">{{ $pct($row['overall']) ?? '—' }}</strong></div>
            </div>
            <div class="d-flex flex-wrap gap-3 mt-2">
                @foreach(array_filter($row['modules'], fn ($value) => $value !== null) as $module => $value)
                    <div>
                        <span class="cell-sub">{{ $module }}</span>
                        <meter min="0" max="100" low="{{ $passPercent }}" optimum="100" value="{{ $value }}" title="{{ $pct($value) }}">{{ $pct($value) }}</meter> <strong>{{ $pct($value) }}</strong>
                    </div>
                @endforeach
            </div>
            @if($row['weakest'])
                <p class="mb-0 mt-2 small"><i class="fas fa-lightbulb me-1 text-warning" aria-hidden="true"></i>Weakest module: {{ $row['weakest'] }}. Extra practice here will help most.</p>
            @endif
        </section>
    @endforeach
@endif

@if($results->isNotEmpty())
    <div class="panel-heading mt-3"><h2>Results</h2></div>
@endif
@foreach($results as $result)
    <section class="panel mt-3 pad-compact">
        <div class="d-flex justify-content-between align-items-center">
            <div><strong>{{ $result->batchExam->name }}</strong><span class="cell-sub">{{ \App\Models\BatchExam::TYPES[$result->batchExam->type] ?? $result->batchExam->type }} &middot; {{ $result->batchExam->batch->name }} &middot; Level {{ $result->batchExam->batch->course->level }} &middot; {{ $result->batchExam->exam_date->format('d M Y') }}</span></div>
            @php $totals = $result->totals(); @endphp
            <div class="text-end">
                <span class="badge {{ $result->outcomeBadge() }}">{{ $result->outcomeLabel() }}</span>
                <span class="cell-sub">Total {{ rtrim(rtrim(number_format($totals['obtained'], 2, '.', ''), '0'), '.') }} / {{ rtrim(rtrim(number_format($totals['max'], 2, '.', ''), '0'), '.') }} &middot; {{ $totals['percent'] }}% &middot; {{ $result->batchExam->passRuleLabel() }}</span>
            </div>
        </div>
        <div class="table-responsive mt-2"><table class="table mb-0">
            <thead><tr><th scope="col">Section</th><th scope="col">Marks</th><th scope="col">Result</th></tr></thead>
            <tbody>
            @foreach($result->sectionMarks->sortBy('section.sort') as $mark)
                <tr>
                    <td>{{ $mark->section->name }}</td>
                    <td>{{ rtrim(rtrim($mark->marks_obtained, '0'), '.') }} / {{ rtrim(rtrim($mark->section->max_marks, '0'), '.') }}</td>
                    <td>@if($result->batchExam->pass_rule === 'none')<span class="text-muted">—</span>@else{!! $mark->passed ? '<span class="badge bg-success">Pass</span>' : '<span class="badge bg-danger">Fail</span>' !!}@endif</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
        @include('exams.files', ['files' => $result->batchExam->materials, 'manage' => false])
        @if($result->activeCertificate)
            <a class="btn btn-outline-success btn-sm mt-2" href="{{ route('certificates.print', $result->activeCertificate) }}" target="_blank" rel="noopener">View certificate</a>
        @endif
    </section>
@endforeach
@if($scheduledExams->isEmpty() && $results->isEmpty())
    <section class="panel mt-3">
        <div class="empty-state">
            <i class="fas fa-file-circle-check mb-2" aria-hidden="true"></i>
            @if(request()->filled('search') || request()->filled('batch_id') || request()->filled('status'))
                <h2 class="h6">No matching exams or results</h2>
                <p>Try another exam name, batch or status.</p>
                <a class="btn btn-outline-primary btn-sm" href="{{ route('student.results') }}">Clear filters</a>
            @else
                <h2 class="h6">No exams scheduled yet</h2>
                <p>Your exams will appear here when scheduled. Results will appear after your marks are recorded.</p>
            @endif
        </div>
    </section>
@endif
@endsection
