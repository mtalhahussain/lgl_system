<?php

namespace App\Http\Controllers;

use App\Models\Batch;
use App\Models\BatchExam;
use App\Models\StudentExamResult;
use App\Models\User;
use App\Services\ExamGradingService;
use App\Services\ExamMaterialService;
use App\Services\ExamProgressService;
use App\Support\ListQuery;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ExamController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware('role:admin,teacher')->except(['studentResults']);
        $this->middleware('role:admin')->only(['edit', 'update']);
    }

    public function studentResults(Request $request)
    {
        $batches = Batch::whereHas('enrollments', fn ($query) => $query->where('student_id', $request->user()->id))
            ->orderBy('name')->pluck('name', 'id');
        $today = today()->toDateString();
        $dateFilters = ['upcoming' => '>=', 'pending' => '<'];
        $statuses = ['upcoming' => 'Upcoming', 'pending' => 'Result Pending', 'passed' => 'Passed', 'failed' => 'Failed'];
        $data = $request->validate([
            'search' => 'nullable|string|max:100',
            'batch_id' => ['nullable', 'integer', Rule::in($batches->keys()->all())],
            'status' => ['nullable', Rule::in(['scheduled', 'today', 'recorded', ...array_keys($statuses)])],
        ]);
        $scheduledQuery = BatchExam::where('status', 'scheduled')
            ->whereDoesntHave('results', fn ($query) => $query->where('student_id', $request->user()->id))
            ->whereHas('batch.enrollments', fn ($query) => $query->where('student_id', $request->user()->id)
                ->whereIn('status', ['active', 'completed']))
            ->with(['batch.course:id,name,level', 'sections', 'materials' => fn ($q) => $q->releasedTo($request->user())]);
        $resultsQuery = StudentExamResult::where('student_id', $request->user()->id)
            ->with(['batchExam.batch.course:id,name,level', 'batchExam.sections', 'sectionMarks.section', 'activeCertificate',
                'batchExam.materials' => fn ($q) => $q->releasedTo($request->user())])
            ->orderByDesc('graded_at');
        $kpis = [];
        $icons = ['upcoming' => 'fa-calendar-days text-primary', 'pending' => 'fa-hourglass-half text-warning'];
        foreach ($dateFilters as $key => $operator) {
            $kpis[] = ['label' => $statuses[$key], 'value' => (clone $scheduledQuery)->whereDate('exam_date', $operator, $today)->count(),
                'icon' => $icons[$key]];
        }
        // Count all personal exams before filtering, including marks-only results.
        $examCount = array_sum(array_column($kpis, 'value')) + (clone $resultsQuery)->count();
        $showSearch = $request->filled('search') || $examCount >= 6;
        $kpis = [...$kpis,
            ['label' => 'Passed', 'value' => (clone $resultsQuery)->where('overall_passed', true)->count(), 'icon' => 'fa-circle-check text-success'],
            ['label' => 'Failed', 'value' => (clone $resultsQuery)->where('overall_passed', false)->count(), 'icon' => 'fa-circle-xmark text-danger'],
        ];
        if ($request->filled('search')) {
            $search = '%'.trim($data['search']).'%';
            $scheduledQuery->where('name', 'like', $search);
            $resultsQuery->whereHas('batchExam', fn ($query) => $query->where('name', 'like', $search));
        }
        if (! empty($data['batch_id'])) {
            $scheduledQuery->where('batch_id', $data['batch_id']);
            $resultsQuery->whereHas('batchExam', fn ($query) => $query->where('batch_id', $data['batch_id']));
        }
        $status = $data['status'] ?? '';
        // Keep old Today links working without adding another dropdown option.
        if ($status === 'today') {
            $scheduledQuery->whereDate('exam_date', $today);
            $resultsQuery->whereRaw('1 = 0');
        } elseif (isset($dateFilters[$status])) {
            $scheduledQuery->whereDate('exam_date', $dateFilters[$status], $today);
            $resultsQuery->whereRaw('1 = 0');
        } elseif ($status === 'scheduled') {
            // Older bookmarks group all ungraded exams.
            $resultsQuery->whereRaw('1 = 0');
        } elseif (in_array($status, ['recorded', 'passed', 'failed'], true)) {
            $scheduledQuery->whereRaw('1 = 0');
            if ($status !== 'recorded') {
                $resultsQuery->where('overall_passed', $status === 'passed');
            }
        }
        $scheduledExams = $scheduledQuery->orderBy('exam_date')->get();
        $results = $resultsQuery->get();
        $filters = [];
        if ($batches->count() > 1) {
            $filters[] = ['name' => 'batch_id', 'label' => 'Batch', 'options' => $batches->all()];
        }
        $filters[] = ['name' => 'status', 'label' => 'Status', 'all' => 'All Exams', 'options' => $statuses];

        // Progress covers all of the student's own results, independent of the filters above.
        $progress = app(ExamProgressService::class)->forStudent($request->user());

        return view('exams.student-results', compact('results', 'scheduledExams', 'kpis', 'filters', 'showSearch', 'progress', 'today'));
    }

    /** Per-batch progress: each student's overall and per-module averages. */
    public function progress(Request $request, ExamProgressService $service)
    {
        $user = $request->user();
        $batches = Batch::with('course:id,level')
            ->when($user->isTeacher(), fn ($query) => $query->where('teacher_id', $user->id))
            ->orderBy('name')->get(['id', 'name', 'course_id']);
        $data = $request->validate([
            'batch' => ['nullable', 'integer', Rule::exists('batches', 'id')],
            'type' => ['nullable', Rule::in(array_keys(BatchExam::TYPES))],
            'format' => ['nullable', Rule::in(['csv'])],
        ]);
        $batch = null;
        $report = null;
        if (! empty($data['batch'])) {
            $batch = Batch::with('course:id,level')->findOrFail($data['batch']);
            abort_if($user->isTeacher() && (int) $batch->teacher_id !== (int) $user->id, 403);
            $report = $service->forBatch($batch, $data['type'] ?? null);
        }

        if (($data['format'] ?? null) === 'csv') {
            abort_unless($user->actsAsAdmin() && $report, 403);
            $number = fn ($value) => $value === null ? '' : rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
            $rows = array_map(fn ($row) => [
                $row['student']->student_id, $row['student']->name, $row['graded'], $number($row['overall']),
                ...array_map($number, array_values($row['modules'])),
                $row['weakest'] ?? '', $row['passed'], $row['failed'], $row['marks_only'],
            ], $report['rows']);

            return ListQuery::download('exam-progress-'.$batch->id, [
                'Student ID', 'Student', 'Exams graded', 'Overall average %',
                ...array_map(fn ($module) => "$module %", BatchExam::SECTIONS),
                'Weakest module', 'Passed', 'Failed', 'Marks only',
            ], $rows);
        }

        return view('exams.progress', ['batches' => $batches, 'batch' => $batch, 'report' => $report,
            'type' => $data['type'] ?? null]);
    }

    public function index(Request $request)
    {
        $exams = BatchExam::query()
            ->with('batch.course:id,name,level')
            ->when(auth()->user()->isTeacher(),
                fn ($q) => $q->whereHas('batch', fn ($b) => $b->where('teacher_id', auth()->id())))
            ->when($request->filled('batch'), fn ($q) => $q->where('batch_id', (int) $request->query('batch')))
            ->orderByDesc('exam_date')->get();

        return view('exams.index', compact('exams'));
    }

    public function create()
    {
        $batches = Batch::with('course:id,name,level')
            ->when(auth()->user()->isTeacher(), fn ($query) => $query->where('teacher_id', auth()->id()))
            ->orderBy('name')->get();

        return view('exams.form', ['exam' => null, 'batches' => $batches, 'sectionNames' => BatchExam::SECTIONS,
            'defaultPercent' => BatchExam::institutePassPercent()]);
    }

    public function store(Request $request)
    {
        $data = $this->validateExam($request);

        $exam = app(ExamMaterialService::class)->save($request, function () use ($data, $request) {
            $batch = Batch::whereKey($data['batch_id'])->lockForUpdate()->firstOrFail();
            abort_if($request->user()->isTeacher() && (int) $batch->teacher_id !== (int) $request->user()->id, 403);

            $exam = BatchExam::create([
                'batch_id' => $data['batch_id'], 'name' => $data['name'],
                'type' => $data['type'], 'exam_date' => $data['exam_date'], 'status' => 'scheduled',
                'marks_mode' => $data['marks_mode'], 'pass_rule' => $data['pass_rule'], 'pass_percent' => $data['pass_percent'],
            ]);
            foreach ($data['sections'] as $i => $s) {
                $exam->sections()->create(['name' => $s['name'], 'max_marks' => $s['max_marks'],
                    'passing_marks' => $s['passing_marks'], 'sort' => $i + 1]);
            }

            return $exam;
        });

        $notifier = app(NotificationService::class);
        $examDate = $exam->exam_date instanceof Carbon ? $exam->exam_date->format('d.m.Y') : (string) $exam->exam_date;
        $notifier->toBatchStudents($exam->batch_id, [
            'type' => 'exam', 'icon' => 'fa-file-pen', 'level' => 'info',
            'title' => 'Exam scheduled',
            'body' => "{$exam->name} is scheduled for {$examDate}.",
            'url' => route('student.results'),
        ]);
        $notifier->toAdmins([
            'type' => 'exam', 'icon' => 'fa-file-pen', 'level' => 'info',
            'title' => 'Exam created',
            'body' => "{$exam->name} scheduled for {$examDate}.",
            'url' => route('exams.show', $exam),
        ], auth()->id());

        return redirect()->route('exams.show', $exam)->with('success', 'Exam created.');
    }

    public function edit(BatchExam $exam)
    {
        $batches = Batch::with('course:id,name,level')->orderBy('name')->get();
        $exam->load('sections');

        return view('exams.form', ['exam' => $exam, 'batches' => $batches, 'sectionNames' => BatchExam::SECTIONS,
            'defaultPercent' => BatchExam::institutePassPercent()]);
    }

    public function update(Request $request, BatchExam $exam)
    {
        $data = $this->validateExam($request);

        app(ExamMaterialService::class)->save($request, function () use ($exam, $data) {
            $exam = BatchExam::lockForUpdate()->findOrFail($exam->id);
            $graded = $exam->results()->exists();
            if ((int) $data['batch_id'] !== $exam->batch_id && ($graded || $exam->materials()->exists())) {
                throw ValidationException::withMessages(['batch_id' => 'An exam with files or results must stay in its original batch.']);
            }
            if ($graded) {
                if ($data['type'] !== $exam->type || count($data['sections']) !== $exam->sections->count()
                    || $data['marks_mode'] !== $exam->marks_mode || $data['pass_rule'] !== $exam->pass_rule
                    || ($data['pass_percent'] === null ? null : (float) $data['pass_percent']) !== ($exam->pass_percent === null ? null : (float) $exam->pass_percent)) {
                    throw ValidationException::withMessages(['sections' => 'Exam type, skills and pass rule are locked after grading.']);
                }
                foreach ($data['sections'] as $s) {
                    $section = $exam->sections->firstWhere('name', $s['name']);
                    if (! $section || (float) $section->max_marks !== (float) $s['max_marks']
                        || (float) $section->passing_marks !== (float) $s['passing_marks']) {
                        throw ValidationException::withMessages(['sections' => 'Cannot change section marks after results have been recorded.']);
                    }
                }
            }
            $exam->update(['batch_id' => $data['batch_id'], 'name' => $data['name'],
                'type' => $data['type'], 'exam_date' => $data['exam_date'],
                'marks_mode' => $data['marks_mode'], 'pass_rule' => $data['pass_rule'], 'pass_percent' => $data['pass_percent']]);
            if (! $graded) {
                $exam->sections()->whereNotIn('name', array_column($data['sections'], 'name'))->delete();
                foreach ($data['sections'] as $i => $s) {
                    $exam->sections()->updateOrCreate(['name' => $s['name']],
                        ['max_marks' => $s['max_marks'], 'passing_marks' => $s['passing_marks'], 'sort' => $i + 1]);
                }
            }

            return $exam;
        });

        return redirect()->route('exams.show', $exam)->with('success', 'Exam updated.');
    }

    public function show(BatchExam $exam)
    {
        $this->authorizeTeacher($exam);
        $exam->load(['batch.course', 'sections', 'results.sectionMarks', 'results.activeCertificate']);

        if (can_route('exams.materials.file')) {
            $exam->load('materials.uploader:id,name');
        }
        $students = User::students()
            ->whereHas('enrollments', fn ($q) => $q->where('batch_id', $exam->batch_id)
                ->whereIn('status', ['active', 'completed']))
            ->orderBy('name')->get(['id', 'name', 'role']);

        $resultsByStudent = $exam->results->keyBy('student_id');

        return view('exams.show', compact('exam', 'students', 'resultsByStudent'));
    }

    public function saveResults(Request $request, BatchExam $exam, ExamGradingService $service)
    {
        $exam->load('sections');
        $this->authorizeTeacher($exam);

        $validated = $request->validate([
            'student_id' => ['required', Rule::exists('enrollments', 'student_id')
                ->where('batch_id', $exam->batch_id)->whereIn('status', ['active', 'completed'])],
            'marks' => ['required', 'array'],
        ]);

        $marks = collect($validated['marks'])->mapWithKeys(fn ($v, $k) => [(int) $k => $v])->all();
        $service->saveStudentResult($exam, (int) $validated['student_id'], $marks, $request->user());

        $notifier = app(NotificationService::class);
        $notifier->toUser((int) $validated['student_id'], [
            'type' => 'exam_result', 'icon' => 'fa-file-circle-check', 'level' => 'success',
            'title' => 'Exam result published',
            'body' => "Your result for {$exam->name} is available.",
            'url' => route('student.results'),
        ]);
        $notifier->toAdmins([
            'type' => 'exam_result', 'icon' => 'fa-file-circle-check', 'level' => 'info',
            'title' => 'Exam result recorded',
            'body' => "A result for {$exam->name} was recorded.",
            'url' => route('exams.show', $exam),
        ], $request->user()->id);

        return back()->with('success', 'Result saved.');
    }

    private function validateExam(Request $request): array
    {
        $request->merge([
            'marks_mode' => $request->input('marks_mode') ?: 'modules',
            // Older callers without a rule keep the original every-module behaviour.
            'pass_rule' => $request->input('pass_rule') ?: 'each_module',
        ]);
        $total = $request->input('marks_mode') === 'total';
        $data = $request->validate([
            'batch_id' => ['required', Rule::exists('batches', 'id')->where(function ($query) use ($request) {
                if ($request->user()->isTeacher()) {
                    $query->where('teacher_id', $request->user()->id);
                }
            })],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(array_keys(BatchExam::TYPES))],
            'exam_date' => ['required', 'date'],
            'marks_mode' => ['required', Rule::in(array_keys(BatchExam::MARKS_MODES))],
            'pass_rule' => ['required', Rule::in(array_keys(BatchExam::PASS_RULES))],
            'pass_percent' => [Rule::requiredIf(in_array($request->input('pass_rule'), ['overall', 'both'], true)),
                'nullable', 'numeric', 'min:1', 'max:100'],
            ...($total ? [
                'total_max_marks' => ['required', 'numeric', 'min:1', 'max:9999.99'],
            ] : [
                'sections' => ['required', 'array', 'max:4', $request->input('type') === 'final' ? 'size:4' : 'min:1'],
                'sections.*.name' => ['required', 'distinct', Rule::in(BatchExam::SECTIONS)],
                'sections.*.max_marks' => ['required', 'numeric', 'min:1', 'max:9999.99'],
                'sections.*.passing_marks' => ['required', 'numeric', 'min:0', 'max:9999.99'],
            ]),
        ], [
            'pass_percent.required' => 'Enter the overall pass percentage.',
            'total_max_marks.required' => 'Enter the total marks for this exam.',
        ]);

        if ($data['type'] === 'final' && $total) {
            throw ValidationException::withMessages(['marks_mode' => 'Final exams are marked per module (all four modules).']);
        }
        if ($data['type'] === 'final' && $data['pass_rule'] === 'none') {
            throw ValidationException::withMessages(['pass_rule' => 'A final exam needs a pass rule.']);
        }
        if ($total && ! in_array($data['pass_rule'], ['overall', 'none'], true)) {
            throw ValidationException::withMessages(['pass_rule' => 'Total-only exams use an overall percentage or no pass/fail.']);
        }
        $data['pass_percent'] = in_array($data['pass_rule'], ['overall', 'both'], true)
            ? round((float) $data['pass_percent'], 2) : null;

        if ($total) {
            $maxCents = (int) round((float) $data['total_max_marks'] * 100);
            // Round the threshold up so the stored passing marks agree with the percentage rule.
            $passCents = $data['pass_percent'] === null ? 0
                : intdiv($maxCents * (int) round($data['pass_percent'] * 100) + 9999, 10000);
            $data['sections'] = [['name' => BatchExam::TOTAL_SECTION, 'max_marks' => $maxCents / 100, 'passing_marks' => $passCents / 100]];
            unset($data['total_max_marks']);

            return $data;
        }

        foreach ($request->input('sections', []) as $i => $s) {
            if (isset($s['max_marks'], $s['passing_marks']) && (float) $s['passing_marks'] > (float) $s['max_marks']) {
                throw ValidationException::withMessages([
                    "sections.$i.passing_marks" => 'Passing marks cannot exceed max marks.',
                ]);
            }
        }

        $data['sections'] = collect($data['sections'])->sortBy(fn ($section) => array_search($section['name'], BatchExam::SECTIONS, true))->values()->all();

        return $data;
    }

    private function authorizeTeacher(BatchExam $exam): void
    {
        abort_if(auth()->user()->isTeacher() && $exam->batch->teacher_id !== auth()->id(), 403);
    }
}
