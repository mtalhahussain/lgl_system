@extends('layouts.admin')
@section('title', $exam->name)
@section('content')
<div class="panel-heading d-flex justify-content-between align-items-center">
    <h1><i class="fas fa-clipboard-list me-2 text-primary" aria-hidden="true"></i>{{ $exam->name }}</h1>
    <div class="d-flex flex-wrap gap-2">
        @if(can_route('exams.progress'))<a class="btn btn-outline-secondary" href="{{ route('exams.progress', ['batch' => $exam->batch_id]) }}"><i class="fas fa-chart-line me-1" aria-hidden="true"></i>Batch progress</a>@endif
        @if(can_route('exams.edit'))<a class="btn btn-outline-secondary" href="{{ route('exams.edit', $exam) }}">Edit exam</a>@endif
    </div>
</div>

<section class="panel pad-compact">
    <div>{{ $exam->batch->name }} &middot; Level {{ $exam->batch->course->level }} &middot; {{ $exam->exam_date->format('d M Y') }} &middot; {{ \App\Models\BatchExam::TYPES[$exam->type] ?? ucfirst($exam->type) }} &middot; Pass rule: {{ $exam->passRuleLabel() }}</div>
    <div class="form-text">To pass: {{ $exam->passRequirement() }}.</div>
</section>

@if(can_route('exams.materials.file'))
    <section class="panel mt-3 pad-compact">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
            <h2 class="h5 mb-0">Exam materials ({{ $exam->materials->count() }})</h2>
            <span class="form-text">Only released files appear in My Result.</span>
        </div>
        @include('exams.files', ['files' => $exam->materials, 'manage' => true])
        <details class="mt-2" @if($errors->has('materials') || $errors->has('materials.*')) open @endif>
            <summary class="fw-semibold">Upload files</summary>
            <form class="mt-3" method="post" action="{{ route('exams.materials.store', $exam) }}" enctype="multipart/form-data">
                @csrf
                @include('exams.uploads')
                <button class="btn btn-primary mt-3">Upload privately</button>
            </form>
        </details>
    </section>
@endif
<section class="panel mt-3">
    <div class="panel-heading"><h2 class="h5">Results</h2></div>
    <div class="table-responsive"><table class="table list-table align-middle">
        <thead><tr>
            <th scope="col">Student</th>
            @foreach($exam->sections as $section)
                <th scope="col">{{ $section->name }}<span class="cell-sub">@if($exam->usesModulePass())pass {{ rtrim(rtrim($section->passing_marks, '0'), '.') }} of {{ rtrim(rtrim($section->max_marks, '0'), '.') }}@else out of {{ rtrim(rtrim($section->max_marks, '0'), '.') }}@endif</span></th>
            @endforeach
            <th scope="col">Total</th>
            <th scope="col">Result</th>
            <th scope="col" class="d-print-none">&nbsp;</th>
        </tr></thead>
        <tbody>
        @forelse($students as $student)
            @php $result = $resultsByStudent->get($student->id); $marks = $result?->sectionMarks->keyBy('exam_section_id'); @endphp
            <tr>
                <td class="cell-main">{{ $student->name }}<span class="cell-sub">{{ $student->student_id }}</span></td>
                @foreach($exam->sections as $section)
                    @php $m = $marks?->get($section->id); @endphp
                    <td><input type="number" step="0.01" min="0" max="{{ $section->max_marks }}"
                               form="res-{{ $student->id }}" name="marks[{{ $section->id }}]" value="{{ $m?->marks_obtained }}"
                               aria-label="{{ $student->name }} ({{ $student->student_id }}) – {{ $section->name }} marks"
                               @class(['form-control form-control-sm w-5-5rem', 'border-danger text-danger' => $exam->usesModulePass() && $m && ! $m->passed])></td>
                @endforeach
                <td class="text-nowrap">
                    @if($result)
                        @php $totals = $result->setRelation('batchExam', $exam)->totals(); @endphp
                        {{ rtrim(rtrim(number_format($totals['obtained'], 2, '.', ''), '0'), '.') }} / {{ rtrim(rtrim(number_format($totals['max'], 2, '.', ''), '0'), '.') }}<span class="cell-sub">{{ $totals['percent'] }}%</span>
                    @else
                        <span class="text-muted">—</span>
                    @endif
                </td>
                <td>
                    @if($result)
                        <span class="badge {{ $result->outcomeBadge() }}">{{ $result->outcomeLabel() }}</span>
                        @if($reason = $result->failReason())<span class="cell-sub">{{ $reason }}</span>@endif
                    @else
                        <span class="text-muted">—</span>
                    @endif
                </td>
                <td class="d-print-none text-nowrap">
                    <button class="btn btn-primary btn-sm" type="submit" form="res-{{ $student->id }}">Save</button>
                    @if($result && $result->overall_passed && ($exam->type === 'final' || $result->activeCertificate) && can_route('certificates.store'))
                        @if($result->activeCertificate)
                            <a class="btn btn-outline-success btn-sm" href="{{ route('certificates.print', $result->activeCertificate) }}" target="_blank" rel="noopener">Cert {{ $result->activeCertificate->certificate_number }}</a>
                        @else
                            <a class="btn btn-outline-primary btn-sm" href="{{ route('certificates.index', ['result' => $result->id]) }}">Issue certificate</a>
                        @endif
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="{{ $exam->sections->count() + 4 }}" class="empty-state">No students enrolled in this batch.</td></tr>
        @endforelse
        </tbody>
    </table></div>

    {{-- Row forms live OUTSIDE the table; inputs/buttons reference them via form="res-{id}" (valid HTML5). --}}
    @foreach($students as $student)
        <form id="res-{{ $student->id }}" method="post" action="{{ route('exams.results.store', $exam) }}" class="d-none">
            @csrf
            <input type="hidden" name="student_id" value="{{ $student->id }}">
        </form>
    @endforeach
</section>
@endsection
