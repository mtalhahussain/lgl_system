@extends('layouts.admin')
@section('title', $exam ? 'Edit exam' : 'New exam')

@section('content')
@php
    $action = $exam ? route('exams.update', $exam) : route('exams.store');
    $sections = collect($sectionNames)->map(fn ($name) => $exam?->sections->firstWhere('name', $name)
        ?? (object) ['name' => $name, 'max_marks' => 25, 'passing_marks' => 15]);
    $chosen = old('type', $exam?->type ?? 'final') === 'final' ? $sectionNames
        : collect(old('sections', $exam?->sections?->toArray() ?? []))->pluck('name')->all();
    $skills = ['Hören' => 'Listening', 'Lesen' => 'Reading', 'Schreiben' => 'Writing', 'Sprechen' => 'Speaking'];
    $marksMode = old('marks_mode', $exam?->marks_mode ?? 'modules');
    $passRule = old('pass_rule', $exam?->pass_rule ?? \App\Models\BatchExam::defaultPassRule($batches->firstWhere('id', (int) old('batch_id'))?->course?->level));
    $percentValue = fn ($value) => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    $passPercent = old('pass_percent', $exam?->pass_percent !== null ? $percentValue($exam->pass_percent) : $percentValue($defaultPercent));
    $totalSection = $exam?->marks_mode === 'total' ? $exam->sections->first() : null;
    $totalMax = old('total_max_marks', $totalSection ? $percentValue($totalSection->max_marks) : 20);
@endphp
<a class="back-link" href="{{ route('exams.index') }}"><i class="fas fa-arrow-left" aria-hidden="true"></i>Back to Exams</a>
<x-list.header icon="fa-clipboard-list" :title="$exam ? 'Edit exam' : 'New exam'" eyebrow="Academics" subtitle="Choose a batch, set the exam date, how marks are entered and how a pass is decided." />

<form class="panel form-panel" method="post" action="{{ $action }}" enctype="multipart/form-data">
    <template data-page-module="exam-form"></template>
    @csrf
    @if($exam) @method('PUT') @endif
    <div class="exam-form-grid">
        <section class="form-section" aria-labelledby="exam-details-heading">
            <h2 class="form-section-title" id="exam-details-heading">Exam details</h2>
            <p class="form-section-note">All fields are required. Use a clear name to identify this exam or retake.</p>
            <div class="mb-3">
                <label class="form-label required" for="batch_id">Batch</label>
                <select class="form-select @error('batch_id') is-invalid @enderror" id="batch_id" name="batch_id" required>
                    <option value="">Select a batch</option>
                    @foreach($batches as $b)
                        <option value="{{ $b->id }}" data-default-rule="{{ \App\Models\BatchExam::defaultPassRule($b->course->level) }}" @selected((int) old('batch_id', $exam->batch_id ?? 0) === $b->id)>{{ $b->name }} ({{ $b->course->level }})</option>
                    @endforeach
                </select>
                @error('batch_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                @if($batches->isEmpty() && auth()->user()->isTeacher())<p class="form-text mb-0">No assigned batches available. Ask Admin to assign a batch before scheduling an exam.</p>
                @elseif($batches->isEmpty())<p class="form-text mb-0">No batches available. @if(can_route('batches.create'))<a href="{{ route('batches.create') }}">Create a batch</a>@endif before scheduling an exam.</p>@endif
            </div>
            <div class="mb-3">
                <label class="form-label required" for="name">Exam name</label>
                <input class="form-control @error('name') is-invalid @enderror" id="name" name="name" value="{{ old('name', $exam->name ?? '') }}" placeholder="e.g. A1 Final — November 2026" required maxlength="255">
                @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="row g-3">
                <div class="col-sm-6">
                    <label class="form-label required" for="type">Type</label>
                    <select class="form-select @error('type') is-invalid @enderror" id="type" name="type" required>
                        @foreach(\App\Models\BatchExam::TYPES as $value => $label)
                            <option value="{{ $value }}" @selected(old('type', $exam->type ?? 'final') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('type')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-sm-6">
                    <label class="form-label required" for="exam_date">Date</label>
                    <input class="form-control @error('exam_date') is-invalid @enderror" id="exam_date" name="exam_date" type="date" value="{{ old('exam_date', $exam ? $exam->exam_date->toDateString() : now()->toDateString()) }}" required>
                    @error('exam_date')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            </div>
        </section>
        <section class="form-section" aria-labelledby="exam-sections-heading">
            <h2 class="form-section-title" id="exam-sections-heading">Marks and pass rule</h2>
            <div class="row g-3 mb-3">
                <div class="col-sm-6">
                    <label class="form-label required" for="marks_mode">Marks entry</label>
                    <select class="form-select @error('marks_mode') is-invalid @enderror" id="marks_mode" name="marks_mode" required>
                        @foreach(\App\Models\BatchExam::MARKS_MODES as $value => $label)
                            <option value="{{ $value }}" @selected($marksMode === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('marks_mode')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-sm-6">
                    <label class="form-label required" for="pass_rule">Pass rule</label>
                    <select class="form-select @error('pass_rule') is-invalid @enderror" id="pass_rule" name="pass_rule" required data-rule-chosen="{{ $exam || old('pass_rule') ? '1' : '' }}">
                        @foreach(\App\Models\BatchExam::PASS_RULES as $value => $label)
                            <option value="{{ $value }}" @selected($passRule === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('pass_rule')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-sm-6" data-pass-percent>
                    <label class="form-label required" for="pass_percent">Overall pass %</label>
                    <input class="form-control @error('pass_percent') is-invalid @enderror" id="pass_percent" name="pass_percent" type="number" min="1" max="100" step="0.01" value="{{ $passPercent }}" required>
                    @error('pass_percent')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-sm-6" data-total-marks>
                    <label class="form-label required" for="total_max_marks">Total marks</label>
                    <input class="form-control @error('total_max_marks') is-invalid @enderror" id="total_max_marks" name="total_max_marks" type="number" min="1" max="9999.99" step="0.01" value="{{ $totalMax }}" required>
                    @error('total_max_marks')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            </div>
            <div class="exam-rule-help" aria-live="polite">
                <strong>How a student passes</strong>
                <p class="mb-0" data-rule-help>A1/A2 normally use the overall percentage; B1 and above normally require every module.</p>
                <p class="exam-rule-warning mb-0" data-rule-warning hidden></p>
            </div>
            @error('sections')<div class="text-danger small" role="alert">{{ $message }}</div>@enderror
            <div data-module-marks>
            <p class="form-section-note" id="section-marks-help" data-skill-help>Select one or more modules. Final exams require all four.</p>
            <div class="table-responsive">
                <table class="table exam-section-table" aria-describedby="section-marks-help">
                    <thead><tr><th scope="col">Module</th><th scope="col">Max marks</th><th scope="col">Passing marks<span class="exam-section-skill" data-passing-note hidden>Not used for the final result with this pass rule</span></th></tr></thead>
                    <tbody>
                    @foreach($sections as $i => $s)
                        <tr>
                            <th scope="row">
                                <label class="exam-section-name">
                                    <input class="form-check-input me-1" type="checkbox" data-exam-skill @checked(in_array($s->name, $chosen, true))>
                                    {{ $s->name }}
                                </label>
                                <span class="exam-section-skill">{{ $skills[$s->name] ?? '' }}</span>
                                <input type="hidden" name="sections[{{ $i }}][name]" value="{{ $s->name }}">
                                @error("sections.$i.name")<div class="text-danger small">{{ $message }}</div>@enderror
                            </th>
                            <td>
                                <label class="visually-hidden" for="section-{{ $i }}-max">{{ $s->name }} maximum marks</label>
                                <input class="form-control @error("sections.$i.max_marks") is-invalid @enderror" id="section-{{ $i }}-max" type="number" step="0.01" min="1" max="9999.99" name="sections[{{ $i }}][max_marks]" value="{{ old("sections.$i.max_marks", $s->max_marks) }}" required>
                                @error("sections.$i.max_marks")<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </td>
                            <td>
                                <label class="visually-hidden" for="section-{{ $i }}-pass">{{ $s->name }} passing marks</label>
                                <input class="form-control @error("sections.$i.passing_marks") is-invalid @enderror" id="section-{{ $i }}-pass" type="number" step="0.01" min="0" max="9999.99" name="sections[{{ $i }}][passing_marks]" value="{{ old("sections.$i.passing_marks", $s->passing_marks) }}" required>
                                @error("sections.$i.passing_marks")<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            </div>
            <div class="exam-pass-note"><i class="fas fa-circle-info me-1" aria-hidden="true"></i>Only a passed final exam qualifies for a certificate. Type, marks and pass rule lock once results are recorded.</div>
        </section>
    </div>
    @if(can_route('exams.materials.store'))
        <section class="form-section border-top">
            @include('exams.uploads')
        </section>
    @endif
    <div class="form-actions">
        <a class="btn btn-outline-secondary" href="{{ route('exams.index') }}">Cancel</a>
        <button class="btn btn-primary" type="submit">{{ $exam ? 'Save exam' : 'Create exam' }}</button>
    </div>
</form>
@endsection
