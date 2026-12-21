<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Batch extends Model
{
    use \App\Models\Concerns\BelongsToBranch;

    /** A batch is taught by a teacher of its branch (home branch or assigned to teach there). */
    protected static function booted(): void
    {
        $check = function (Batch $batch) {
            if (! $batch->teacher_id || ($batch->exists && ! $batch->isDirty('teacher_id'))) {
                return;
            }
            $teacher = User::withoutGlobalScope(\App\Models\Scopes\BranchScope::class)->find($batch->teacher_id);
            if ($teacher && $teacher->role === 'teacher' && ! $teacher->teachesInBranch((int) $batch->branch_id)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['teacher_id' => 'This teacher is not assigned to this branch. Add the branch to the teacher first.']);
            }
        };
        static::creating($check);
        static::updating($check);
    }

    use HasFactory;

    public function teacherPayments()
    {
        return $this->hasManyThrough(\App\Models\TeacherPayment::class, \App\Models\BatchTeacherEarning::class, 'batch_id', 'batch_teacher_earning_id');
    }

    public function batchTeacherEarnings()
    {
        return $this->hasMany(\App\Models\BatchTeacherEarning::class);
    }
    use HasFactory;

    protected $fillable = [
        'course_id',
        'teacher_id',
        'name',
        'start_date',
        'end_date',
        'max_students',
        'status',
        'meeting_platform',
        'meeting_link',
        'meeting_password',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'max_students' => 'integer',
        ];
    }

    public static function automaticName(int $number, string $startDate): string
    {
        return 'BTC-'.str_pad((string) $number, 3, '0', STR_PAD_LEFT).'-'.\Carbon\Carbon::parse($startDate)->format('M-y');
    }

    // Relationships
    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function teacher()
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    public function enrollments()
    {
        return $this->hasMany(Enrollment::class);
    }

    public function activeEnrollments()
    {
        return $this->enrollments()->where('status', 'active');
    }

    public function classSessions()
    {
        return $this->hasMany(ClassSession::class);
    }

    public function schedules()
    {
        return $this->hasMany(BatchSchedule::class);
    }

    /** Ordered Mon..Sun then start time; safe to call after eager loading. */
    public function orderedSchedules()
    {
        $order = array_flip(array_keys(BatchSchedule::WEEKDAYS));

        return $this->schedules->sortBy(fn ($row) => [$order[$row->weekday] ?? 9, $row->getRawOriginal('start_time')])->values();
    }

    /** Planned class minutes per week from the schedule template. */
    public function weeklyMinutes(): int
    {
        return (int) $this->schedules->sum(fn ($row) => $row->minutes());
    }

    /** Planned class hours per week (one decimal). */
    public function weeklyHours(): float
    {
        return round($this->weeklyMinutes() / 60, 1);
    }

    public function exams()
    {
        return $this->hasMany(Exam::class);
    }

    public function teacherEarnings()
    {
        return $this->hasMany(TeacherEarning::class);
    }

    public function certificates()
    {
        return $this->hasMany(Certificate::class);
    }

    public function feeInstallments()
    {
        return $this->hasManyThrough(FeeInstallment::class, Enrollment::class);
    }

    // Scopes
    public function scopeDeletable($query)
    {
        // Planned classes alone are disposable. Preserve teaching, attendance and linked records.
        $query->whereDoesntHave('classSessions', function ($sessions) {
            $sessions->where('status', '!=', 'scheduled')
                ->orWhereHas('attendances')->orWhereHas('makeupClasses')
                ->orWhere('biometric_active', true)
                ->orWhereExists(fn ($punch) => $punch->selectRaw('1')->from('biometric_punches')
                    ->whereColumn('biometric_punches.class_session_id', 'class_sessions.id'));
            foreach (['teaching_status', 'teaching_started_at', 'teaching_recorded_at', 'teaching_recorded_by',
                'teaching_reason', 'makeup_for_id', 'biometric_start_time', 'biometric_end_time',
                'recording_link', 'materials', 'homework', 'description'] as $field) {
                $sessions->orWhereNotNull($field);
            }
        });

        // Include inactive and legacy records, even where older foreign keys cascade.
        foreach (['enrollments', 'batch_exams', 'exams', 'certificates',
            'teacher_dues', 'teacher_earnings', 'batch_teacher_earnings'] as $table) {
            $query->whereNotExists(fn ($linked) => $linked->selectRaw('1')->from($table)
                ->whereColumn($table.'.batch_id', 'batches.id'));
        }

        return $query->whereNotExists(fn ($linked) => $linked->selectRaw('1')->from('enrollments')
            ->whereColumn('enrollments.transferred_to_batch_id', 'batches.id'));
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'ongoing');
    }

    public function scopeUpcoming($query)
    {
        return $query->where('status', 'upcoming');
    }

    public function scopeCompleted($query)
    {
        return $query->where('status', 'completed');
    }

    // Helper methods
    // Date-derived status; the end date itself still counts as ongoing. Cancellation is handled by callers.
    public static function statusForDates($startDate, $endDate, $today = null): string
    {
        $today = \Illuminate\Support\Carbon::parse($today ?? today())->startOfDay();
        if ($endDate && \Illuminate\Support\Carbon::parse($endDate)->startOfDay()->lt($today)) {
            return 'completed';
        }

        return \Illuminate\Support\Carbon::parse($startDate)->startOfDay()->lte($today) ? 'ongoing' : 'upcoming';
    }

    /**
     * Keeps enrollments in step with the batch: a completed batch completes its active enrollments,
     * and a batch moved back to upcoming/ongoing reactivates them. Withdrawn and transferred ones stay.
     * Fees are untouched; any outstanding balance remains payable.
     */
    public function syncEnrollmentStatuses(?int $actorId = null): int
    {
        [$from, $to] = match ($this->status) {
            'completed' => ['active', 'completed'],
            'upcoming', 'ongoing' => ['completed', 'active'],
            default => [null, null],
        };
        if (! $from) {
            return 0;
        }
        $ids = $this->enrollments()->where('status', $from)->lockForUpdate()->pluck('id');
        foreach ($ids as $id) {
            Enrollment::whereKey($id)->update(['status' => $to]);
            AuditLog::create(['actor_id' => $actorId, 'action' => 'enrollment.status_synced', 'subject_type' => 'enrollment',
                'subject_id' => $id, 'changes' => ['before' => ['status' => $from], 'after' => ['status' => $to], 'batch_status' => $this->status]]);
        }
        if ($to === 'completed' && $ids->isNotEmpty()) {
            app(\App\Services\LevelPlanService::class)->batchCompleted($this);
        }

        return $ids->count();
    }

    public function getCurrentEnrollmentCount()
    {
        return $this->activeEnrollments()->count();
    }

    public function hasCapacity()
    {
        return $this->getCurrentEnrollmentCount() < $this->max_students;
    }

    public function getAvailableSpotsAttribute()
    {
        return $this->max_students - $this->getCurrentEnrollmentCount();
    }

    public function isOnline()
    {
        return in_array($this->meeting_platform, ['zoom', 'google_meet']);
    }
}
