@extends('layouts.admin')
@section('title', 'My Result')
@section('content')
<x-list.header icon="fa-square-poll-vertical" title="My Result" eyebrow="Academics" subtitle="Check your exam dates, marks and results." />
<x-list.kpis :items="$kpis" />
<div class="panel mb-3">
    <x-list.toolbar :filters="$filters" :search="$showSearch ? 'Search exam name…' : null" :per-page="false" />
</div>

@if($scheduledExams->isNotEmpty() || $results->isNotEmpty())
    @php
        $num = fn ($value) => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
        $rows = $scheduledExams->map(fn ($exam) => [$exam, null])
            ->concat($results->map(fn ($result) => [$result->batchExam, $result]));
    @endphp
    <section class="panel mt-3">
        <div class="panel-heading"><h2>Exams</h2></div>
        <div class="table-responsive">
            <table class="table list-table mb-0">
                <thead><tr><th scope="col">Exam</th><th scope="col">Date</th><th scope="col">Status</th><th scope="col">Marks</th></tr></thead>
                <tbody>
                    @foreach($rows as [$exam, $result])
                        @php
                            $date = $exam->exam_date->toDateString();
                            $totals = $result?->totals();
                            $moduleRule = $exam->usesModulePass();
                        @endphp
                        <tr>
                            <td>
                                <strong>{{ $exam->name }}</strong>
                                <span class="cell-sub">{{ \App\Models\BatchExam::TYPES[$exam->type] ?? $exam->type }} &middot; {{ $exam->batch->name }} &middot; {{ $exam->batch->course->name }} ({{ $exam->batch->course->level }})</span>
                                @if(!$result)<span class="cell-sub">{{ $exam->sections->pluck('name')->join(', ') }}</span>@endif
                                @if($result?->activeCertificate)
                                    <a class="btn btn-outline-success btn-sm mt-2" href="{{ route('certificates.print', $result->activeCertificate) }}" target="_blank" rel="noopener">View certificate</a>
                                @endif
                            </td>
                            <td>{{ $exam->exam_date->format('d M Y') }}
                                @if($date === $today)<span class="badge bg-warning text-dark">Today</span>@endif
                            </td>
                            <td>
                                @if($result)
                                    <span class="badge {{ $result->outcomeBadge() }}">{{ $result->outcomeLabel() }}</span>
                                @elseif($date < $today)
                                    <span class="badge bg-warning text-dark">Result Pending</span>
                                @else
                                    <span class="badge bg-primary">Upcoming</span>
                                @endif
                            </td>
                            <td class="text-nowrap">{{ $totals ? $num($totals['obtained']).' / '.$num($totals['max']) : '—' }}</td>
                        </tr>
                        @if($result)
                            <tr><td colspan="4">
                                <details>
                                    <summary class="summary-sm">View result details</summary>
                                    @if($reason = $result->failReason())<p class="mb-0 mt-2 small text-danger">{{ $reason }}</p>@endif
                                    <div class="table-responsive mt-2"><table class="table mb-0">
                                        <thead><tr><th scope="col">Module</th><th scope="col">Marks</th>@if($moduleRule)<th scope="col">Needed</th><th scope="col">Result</th>@endif</tr></thead>
                                        @if($exam->marks_mode !== 'total')
                                            <tbody>
                                            @foreach($result->sectionMarks->sortBy('section.sort') as $mark)
                                                <tr>
                                                    <td>{{ $mark->section->name }}</td>
                                                    <td>{{ $num($mark->marks_obtained) }} / {{ $num($mark->section->max_marks) }}</td>
                                                    @if($moduleRule)
                                                        <td>{{ $num($mark->section->passing_marks) }}</td>
                                                        <td><span class="badge {{ $mark->passed ? 'bg-success' : 'bg-danger' }}">{{ $mark->passed ? 'Pass' : 'Fail' }}</span></td>
                                                    @endif
                                                </tr>
                                            @endforeach
                                            </tbody>
                                        @endif
                                        <tfoot><tr class="fw-semibold">
                                            <th scope="row">Total</th>
                                            <td @if($moduleRule) colspan="3" @endif>{{ $num($totals['obtained']) }} / {{ $num($totals['max']) }} ({{ $totals['percent'] }}%)</td>
                                        </tr></tfoot>
                                    </table></div>
                                    <p class="form-text mb-0 mt-2">{{ $exam->pass_rule === 'none' ? '' : 'To pass: ' }}{{ $exam->passRequirement() }}.</p>
                                </details>
                            </td></tr>
                        @endif
                        @if($exam->materials->isNotEmpty())
                            <tr><td colspan="4">@include('exams.files', ['files' => $exam->materials, 'manage' => false])</td></tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endif
@if(! empty($progress))
    @php $pct = fn ($value) => $value === null ? null : rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.').'%'; $passPercent = \App\Models\BatchExam::institutePassPercent(); @endphp
    <details class="mt-3">
        <summary class="fw-semibold">My progress (average of all exams)</summary>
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
    </details>
@endif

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
