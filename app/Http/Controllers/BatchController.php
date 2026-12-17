<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\ClassSession;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\BatchPayrollCalculator;
use App\Services\BatchSessionScheduler;
use App\Support\ListQuery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BatchController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware('role:admin,teacher')->only(['index', 'show']);
        $this->middleware('role:admin')->except(['apiIndex', 'apiShow', 'index', 'show']);
    }

    public function index(Request $request)
    {
        $statuses = ['upcoming' => 'Upcoming', 'ongoing' => 'Ongoing', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];
        if (auth()->user()->isTeacher()) {
            $list = ListQuery::for(Batch::where('teacher_id', auth()->id())
                ->select('id', 'name', 'course_id', 'start_date', 'end_date', 'status', 'max_students')
                ->with(['course:id,name,level', 'schedules'])->withCount('activeEnrollments'), $request)
                ->search(['name'])
                ->filter('status', fn ($query, $status) => $query->where('status', $status), array_keys($statuses))
                ->sorts(['name' => 'name', 'start' => 'start_date'], '-start');
            $batches = $list->paginate();
            $filters = [['name' => 'status', 'label' => 'Status', 'options' => $statuses]];

            return view('academic.batches', compact('batches', 'filters'));
        }
        $courses = Course::orderBy('name')->get(['id', 'name', 'level'])
            ->mapWithKeys(fn ($course) => [$course->id => ($course->level ? $course->level.' — ' : '').$course->name]);
        $teachers = User::where('role', 'teacher')->orderBy('name')->pluck('name', 'id');
        $platforms = ['zoom' => 'Online', 'google_meet' => 'Online', 'in_person' => 'In person'];
        $list = ListQuery::for(Batch::with(['course:id,name,level', 'teacher:id,name'])->withCount('activeEnrollments'), $request)
            ->search(['name', 'course.name'])
            ->filter('course_id', fn ($query, $id) => $query->where('course_id', $id), $courses->keys()->all())
            ->filter('teacher_id', fn ($query, $id) => $query->where('teacher_id', $id), $teachers->keys()->all())
            ->filter('status', fn ($query, $status) => $query->where('status', $status), array_keys($statuses))
            ->filter('platform', fn ($query, $platform) => $platform === 'online'
                ? $query->whereIn('meeting_platform', ['zoom', 'google_meet'])
                : $query->where('meeting_platform', $platform), ['online', 'in_person', 'zoom', 'google_meet'])
            ->sorts(['name' => 'name', 'start' => 'start_date', 'capacity' => 'max_students'], '-start');
        if ($list->wantsCsv()) {
            return $list->csv('batches', ['Batch' => fn ($batch) => $batch->name, 'Course' => fn ($batch) => $batch->course?->name,
                'Teacher' => fn ($batch) => $batch->teacher?->name, 'Start' => fn ($batch) => $batch->start_date?->toDateString(),
                'End' => fn ($batch) => $batch->end_date?->toDateString(), 'Active students' => fn ($batch) => $batch->active_enrollments_count,
                'Capacity' => fn ($batch) => $batch->max_students, 'Status' => fn ($batch) => $batch->status,
                'Platform' => fn ($batch) => $platforms[$batch->meeting_platform] ?? $batch->meeting_platform]);
        }
        $counts = $list->counts(['ongoing' => "batches.status = 'ongoing'", 'upcoming' => "batches.status = 'upcoming'", 'completed' => "batches.status = 'completed'"]);
        $open = $list->totalsQuery()->whereIn('status', ['upcoming', 'ongoing'])->withCount('activeEnrollments')->get(['id', 'max_students']);
        $kpis = [['label' => 'Ongoing', 'value' => $counts['ongoing'], 'icon' => 'fa-play'],
            ['label' => 'Upcoming', 'value' => $counts['upcoming'], 'icon' => 'fa-clock'],
            ['label' => 'Completed', 'value' => $counts['completed'], 'icon' => 'fa-check'],
            ['label' => 'Seats left', 'value' => $open->sum(fn ($batch) => max(0, $batch->max_students - $batch->active_enrollments_count)), 'icon' => 'fa-chair', 'note' => 'In upcoming and ongoing batches']];
        $filters = [['name' => 'course_id', 'label' => 'Level', 'options' => $courses], ['name' => 'teacher_id', 'label' => 'Teacher', 'options' => $teachers],
            ['name' => 'status', 'label' => 'Status', 'options' => $statuses], ['name' => 'platform', 'label' => 'Platform', 'options' => ['in_person' => 'In person', 'online' => 'Online']]];

        $batches = $list->paginate();
        $candidates = $batches->getCollection()->modelKeys();
        $deletable = $candidates && can_route('batches.delete-unused')
            ? Batch::deletable()->whereKey($candidates)->pluck('id')->all() : [];

        return view('admin.batches.index', ['batches' => $batches, 'deletable' => $deletable, 'kpis' => $kpis, 'filters' => $filters, 'platforms' => $platforms]);
    }

    public function create()
    {
        $courses = Course::all();
        $teachers = User::where('role', 'teacher')->get();

        return view('admin.batches.form', ['batch' => null, 'courses' => $courses, 'teachers' => $teachers]);
    }

    public function store(Request $request)
    {
        [$data, $schedule] = $this->validatedBatch($request);
        $created = DB::transaction(function () use ($data, $schedule) {
            $data['name'] = 'BTC-'.\Illuminate\Support\Str::ulid();
            $batch = Batch::create($data);
            $batch->update(['name' => Batch::automaticName($batch->id, $data['start_date'])]);
            $this->saveSchedule($batch, $schedule);

            return app(BatchSessionScheduler::class)->generate($batch, auth()->id());
        });

        if (empty($data['teacher_id'])) {
            return redirect()->route('batches.index')->with('success', 'Batch created. Assign a teacher to schedule classes.');
        }

        return redirect()->route('batches.index')->with('success', "Batch created successfully. {$created} regular classes scheduled automatically.");
    }

    public function show(Batch $batch)
    {
        $this->authorize('view', $batch);
        $batch = Batch::select('id', 'name', 'course_id', 'teacher_id', 'start_date', 'end_date', 'status', 'max_students', 'meeting_platform', 'meeting_link')->findOrFail($batch->id);
        $batch->load(['course:id,name,level', 'teacher:id,name', 'schedules']);
        $students = Enrollment::where('batch_id', $batch->id)->whereIn('status', ['active', 'completed'])
            ->with('student:id,name,role')->get(['id', 'student_id', 'enrollment_date', 'status'])
            ->sortBy(fn ($row) => $row->student?->name)->values();
        $sessions = ClassSession::where('batch_id', $batch->id)->where('status', '!=', 'cancelled')
            ->select('id', 'topic', 'session_date', 'start_time', 'end_time', 'status')->orderBy('session_date')->orderBy('start_time')->get();
        $upcoming = $sessions->filter(fn ($session) => $session->status === 'scheduled' && $session->session_date->gte(today()))->take(5);
        $held = $sessions->where('status', 'completed')->count();

        $handovers = auth()->user()->isAdmin() ? BatchPayrollCalculator::changes($batch) : collect();
        $teacherNames = $handovers->isEmpty() ? collect() : User::whereIn('id', $handovers->flatMap(fn ($log) => [
            $log->changes['before']['teacher_id'] ?? null, $log->changes['after']['teacher_id'] ?? null,
        ])->filter()->unique())->pluck('name', 'id');

        return view('academic.batch', compact('batch', 'students', 'upcoming', 'held', 'handovers', 'teacherNames'));
    }

    public function edit(Batch $batch)
    {
        $courses = Course::all();
        $teachers = User::where('role', 'teacher')->get();

        return view('admin.batches.form', compact('batch', 'courses', 'teachers'));
    }

    public function update(Request $request, Batch $batch)
    {
        [$data, $schedule] = $this->validatedBatch($request);
        $change = $request->validate([
            'effective_date' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'original_teacher_id' => 'sometimes|integer',
        ]);
        $created = DB::transaction(function () use ($batch, $data, $schedule, $change) {
            $batch = Batch::lockForUpdate()->findOrFail($batch->id);
            if ((int) $data['course_id'] !== $batch->course_id && $batch->enrollments()->exists()) {
                throw ValidationException::withMessages(['course_id' => 'An enrolled batch must keep its original course.']);
            }
            if ($data['max_students'] < $batch->activeEnrollments()->count()) {
                throw ValidationException::withMessages(['max_students' => 'Capacity cannot be lower than active enrollment count.']);
            }
            if ($batch->teacher_id && array_key_exists('teacher_id', $data) && $data['teacher_id'] === null) {
                throw ValidationException::withMessages(['teacher_id' => 'Choose a replacement teacher for an assigned batch.']);
            }
            if (isset($change['original_teacher_id']) && (int) $change['original_teacher_id'] !== $batch->teacher_id) {
                throw ValidationException::withMessages(['teacher_id' => 'Teacher assignment changed. Reload this batch before editing.']);
            }
            $replacement = (int) ($data['teacher_id'] ?? $batch->teacher_id);
            $handover = BatchPayrollCalculator::handover($batch, $replacement, $change['effective_date'] ?? null);
            if (isset($change['effective_date']) && (! isset($handover['effective_date'])
                || $change['effective_date'] < $data['start_date'] || $change['effective_date'] > $data['end_date'])) {
                throw ValidationException::withMessages(['effective_date' => 'Choose a replacement for a running batch and a date within its schedule.']);
            }
            $before = $batch->only(['teacher_id', 'max_students', 'status']);
            $batch->update($data);
            $this->saveSchedule($batch, $schedule);
            $batch->syncEnrollmentStatuses(auth()->id());
            AuditLog::create(['actor_id' => auth()->id(), 'action' => 'batch.updated',
                'subject_type' => 'batch', 'subject_id' => $batch->id,
                'changes' => $handover + ['before' => $before, 'after' => $batch->only(['teacher_id', 'max_students', 'status'])]]);

            return app(BatchSessionScheduler::class)->generate($batch, auth()->id());
        }, 3);

        return redirect()->route('batches.show', $batch)->with('success', "Batch updated successfully. {$created} missing regular classes scheduled; existing classes unchanged.");
    }

    private function validatedBatch(Request $request): array
    {
        $data = $request->validate([
            'name' => 'exclude',
            'course_id' => ['required', Rule::exists('courses', 'id')->where('is_active', true)],
            'teacher_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('role', 'teacher')->where('is_active', true)],
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'max_students' => 'required|integer|min:1|max:500',
            // Only cancellation is manual; any other value means "follow the dates".
            'status' => 'nullable|in:auto,upcoming,ongoing,completed,cancelled',
            'meeting_platform' => 'required|in:in_person,zoom,google_meet',
            'meeting_link' => 'nullable|url:http,https|max:2000',
            'notes' => 'nullable|string|max:2000',
            // Every batch needs at least one recurring weekly class day/time.
            'schedule' => 'required|array|min:1|max:7',
            'schedule.*.weekday' => 'nullable|in:mon,tue,wed,thu,fri,sat,sun',
            'schedule.*.start' => 'nullable|date_format:H:i',
            'schedule.*.end' => 'nullable|date_format:H:i',
        ], [], ['course_id' => 'level']);
        $data['status'] = ($data['status'] ?? null) === 'cancelled'
            ? 'cancelled' : Batch::statusForDates($data['start_date'], $data['end_date'] ?? null);

        $schedule = $this->cleanSchedule($request->input('schedule', []));
        if (! $schedule) {
            throw ValidationException::withMessages(['schedule' => 'Add at least one class day with a start and end time.']);
        }
        if ($schedule && empty($data['end_date'])) {
            throw ValidationException::withMessages(['end_date' => 'Set an end date to create regular classes from the weekly schedule.']);
        }
        unset($data['schedule']);

        return [$data, $schedule];
    }

    /** Drops blank rows, requires each used row to be complete with end after start. */
    private function cleanSchedule(array $rows): array
    {
        $clean = [];
        foreach ($rows as $row) {
            $weekday = $row['weekday'] ?? null;
            $start = $row['start'] ?? null;
            $end = $row['end'] ?? null;
            if (! $weekday && ! $start && ! $end) {
                continue;
            }
            if (! $weekday || ! $start || ! $end) {
                throw ValidationException::withMessages(['schedule' => 'Each class day needs a day, start time and end time.']);
            }
            if (strtotime($end) <= strtotime($start)) {
                throw ValidationException::withMessages(['schedule' => 'Class end time must be after start time.']);
            }
            $clean[] = ['weekday' => $weekday, 'start_time' => $start, 'end_time' => $end];
        }

        $days = array_column($clean, 'weekday');
        if (count($days) !== count(array_unique($days))) {
            throw ValidationException::withMessages(['schedule' => 'Each weekday can be selected only once.']);
        }

        return $clean;
    }

    private function saveSchedule(Batch $batch, array $schedule): void
    {
        $batch->schedules()->delete();
        foreach ($schedule as $row) {
            $batch->schedules()->create($row);
        }
    }

    public function deleteUnused(Batch $batch)
    {
        DB::transaction(function () use ($batch) {
            $locked = Batch::lockForUpdate()->findOrFail($batch->id);
            $planned = $locked->classSessions()->lockForUpdate()->pluck('id');
            if (! Batch::deletable()->whereKey($locked->id)->exists()) {
                throw ValidationException::withMessages(['batch' => 'Only batches without enrollment, class activity or other linked history can be deleted. Use Cancel batch to preserve history.']);
            }
            AuditLog::create(['actor_id' => auth()->id(), 'action' => 'batch.deleted',
                'subject_type' => 'batch', 'subject_id' => $locked->id,
                'changes' => $locked->only(['name', 'course_id', 'teacher_id', 'status']) + ['scheduled_classes' => $planned->count()]]);
            $locked->delete();
        }, 3);

        return redirect()->route('batches.index')->with('success', 'Unused batch deleted.');
    }

    public function destroy(Batch $batch)
    {
        $batch->update(['status' => 'cancelled']);

        return redirect()->route('batches.index')->with('success', 'Batch cancelled. Enrollment and session history preserved.');
    }

    // API methods for backward compatibility
    public function apiIndex(Request $request)
    {
        $this->authorize('viewAny', Batch::class);

        $query = Batch::with(['course', 'teacher']);

        if ($request->has('course_id')) {
            $query->where('course_id', $request->course_id);
        }

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        $batches = $query->paginate(10);

        return response()->json($batches);
    }

    public function apiShow(Batch $batch)
    {
        $this->authorize('view', $batch);
        $batch->load(['course', 'teacher', 'activeEnrollments', 'classSessions']);

        return response()->json($batch);
    }

    public function enrollments(Batch $batch)
    {
        $this->authorize('view', $batch);

        $enrollments = $batch->enrollments()
            ->with(['student', 'feeInstallments'])
            ->paginate(15);

        return response()->json($enrollments);
    }

    public function sessions(Batch $batch)
    {
        $this->authorize('view', $batch);

        $sessions = $batch->classeSessions()
            ->with(['attendances.student'])
            ->orderBy('session_date', 'desc')
            ->paginate(15);

        return response()->json($sessions);
    }

    public function earnings(Batch $batch)
    {
        $this->authorize('viewFinancials', $batch);

        $earnings = $batch->teacherEarnings()
            ->orderBy('year', 'desc')
            ->orderBy('month', 'desc')
            ->paginate(12);

        return response()->json($earnings);
    }
}
