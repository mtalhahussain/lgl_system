@extends('layouts.admin')
@section('title', 'Exam progress')
@section('content')
@php
    $pct = fn ($value) => $value === null ? null : rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.').'%';
    $passPercent = \App\Models\BatchExam::institutePassPercent();
@endphp
<a class="back-link" href="{{ route('exams.index') }}"><i class="fas fa-arrow-left" aria-hidden="true"></i>Back to Exams</a>
<x-list.header icon="fa-chart-line" title="Exam progress" eyebrow="Academics" subtitle="Each student's overall average and module-wise averages across recorded exams." />

<form class="panel pad-compact d-flex flex-wrap align-items-end gap-2" method="get" action="{{ route('exams.progress') }}">
    <div>
        <label class="form-label" for="progress-batch">Batch</label>
        <select class="form-select @error('batch') is-invalid @enderror" id="progress-batch" name="batch" required>
            <option value="">Choose a batch</option>
            @foreach($batches as $option)
                <option value="{{ $option->id }}" @selected($batch?->id === $option->id)>{{ $option->name }} ({{ $option->course?->level }})</option>
            @endforeach
        </select>
    </div>
    <div>
        <label class="form-label" for="progress-type">Exam type</label>
        <select class="form-select @error('type') is-invalid @enderror" id="progress-type" name="type">
            <option value="">All types</option>
            @foreach(\App\Models\BatchExam::TYPES as $value => $label)
                <option value="{{ $value }}" @selected($type === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <button class="btn btn-primary" type="submit">Show</button>
    @if($report && auth()->user()->actsAsAdmin())
        <a class="btn btn-outline-secondary" href="{{ route('exams.progress', array_filter(['batch' => $batch->id, 'type' => $type, 'format' => 'csv'])) }}"><i class="fas fa-file-csv me-1" aria-hidden="true"></i>Export CSV</a>
    @endif
</form>

@if(! $report)
    <section class="panel mt-3">
        <div class="empty-state">
            <i class="fas fa-chart-line mb-2" aria-hidden="true"></i>
            <p class="mb-0">Choose a batch to see progress.</p>
            @if($batches->isEmpty())<p class="form-text mb-0">No batches available.</p>@endif
        </div>
    </section>
@else
    <section class="panel mt-3 pad-compact">
        <div class="d-flex flex-wrap justify-content-between gap-2">
            <div><strong>{{ $batch->name }}</strong><span class="cell-sub">Level {{ $batch->course?->level }} &middot; {{ $report['exam_count'] }} {{ \Illuminate\Support\Str::plural('exam', $report['exam_count']) }}{{ $type ? ' · '.(\App\Models\BatchExam::TYPES[$type] ?? $type) : '' }}</span></div>
            <div class="d-flex flex-wrap gap-3" aria-label="Batch module averages">
                @foreach($report['batch_modules'] as $module => $value)
                    <div>
                        <span class="cell-sub">{{ $module }}</span>
                        @if($value === null)<span class="text-muted">—</span>
                        @else<meter min="0" max="100" low="{{ $passPercent }}" optimum="100" value="{{ $value }}" title="{{ $pct($value) }}">{{ $pct($value) }}</meter> <strong>{{ $pct($value) }}</strong>@endif
                    </div>
                @endforeach
            </div>
        </div>
    </section>
    <section class="panel mt-3">
        <div class="table-responsive"><table class="table list-table align-middle">
            <thead><tr>
                <th scope="col">Student</th>
                <th scope="col">Exams graded</th>
                <th scope="col">Overall average</th>
                @foreach(\App\Models\BatchExam::SECTIONS as $module)<th scope="col">{{ $module }}</th>@endforeach
                <th scope="col">Weakest</th>
                <th scope="col">Passed / Failed / Marks only</th>
            </tr></thead>
            <tbody>
            @forelse($report['rows'] as $row)
                <tr>
                    <td class="cell-main">{{ $row['student']->name }}<span class="cell-sub">{{ $row['student']->student_id }}</span></td>
                    <td>{{ $row['graded'] }}</td>
                    <td>@if($row['overall'] === null)<span class="text-muted">—</span>@else<strong @class(['text-danger' => $row['overall'] < $passPercent])>{{ $pct($row['overall']) }}</strong>@endif</td>
                    @foreach($row['modules'] as $module => $value)
                        <td>@if($value === null)<span class="text-muted">—</span>@else<span @class(['text-danger' => $value < $passPercent, 'fw-semibold' => $row['weakest'] === $module])>{{ $pct($value) }}</span>@endif</td>
                    @endforeach
                    <td>{!! $row['weakest'] ? '<span class="badge bg-warning text-dark">'.e($row['weakest']).'</span>' : '<span class="text-muted">—</span>' !!}</td>
                    <td>{{ $row['passed'] }} / {{ $row['failed'] }} / {{ $row['marks_only'] }}</td>
                </tr>
            @empty
                <tr><td colspan="{{ count(\App\Models\BatchExam::SECTIONS) + 5 }}" class="empty-state">No students in this batch.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        <p class="form-text px-3 pb-3 mb-0">Every graded exam counts equally. Module averages use module-wise exams only; total-only quizzes count towards the overall average. Values under {{ $pct($passPercent) }} (institute pass percentage) are shown in red. Weakest needs at least two modules with marks.</p>
    </section>
@endif
@endsection
