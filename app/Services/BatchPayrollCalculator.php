<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\ClassSession;
use App\Models\TeacherDue;
use App\Models\User;
use App\Support\Money;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class BatchPayrollCalculator
{
    public static function changes(Batch $batch): Collection
    {
        return AuditLog::where('subject_type', 'batch')->where('subject_id', $batch->id)
            ->whereIn('action', ['batch.updated', 'batch.teacher_reassigned'])->latest('id')->get()
            ->filter(fn ($log) => ($log->changes['before']['teacher_id'] ?? null) != ($log->changes['after']['teacher_id'] ?? null));
    }

    public static function effectiveDate(AuditLog $log): string
    {
        return $log->changes['effective_date'] ?? $log->created_at->toDateString();
    }

    /** Both callers hold the batch lock. A dated handover covers the entire selected day. */
    public static function handover(Batch $batch, int $replacement, ?string $date, bool $bulk = false): array
    {
        if (! $batch->teacher_id || $batch->teacher_id === $replacement || $batch->status !== 'ongoing') {
            return [];
        }
        if (! $date) {
            return ['settlement' => 'batch_completion'];
        }
        $start = $batch->start_date->toDateString();
        if ($bulk) {
            $date = max($date, $start);
        }
        $previous = self::changes($batch)->first();
        if ($date < $start || $date > today()->toDateString() || ($batch->end_date && $date > $batch->end_date->toDateString())
            || ($previous && ! empty($previous->changes['before']['teacher_id']) && $date <= self::effectiveDate($previous))) {
            throw ValidationException::withMessages(['effective_date' => $batch->name.': choose a date within the batch, after its last teacher change and no later than today. Leave blank to change from now.']);
        }
        if (TeacherDue::open()->where('batch_id', $batch->id)->exists()) {
            throw ValidationException::withMessages(['effective_date' => 'Review existing payroll for '.$batch->name.' before backdating a teacher change.']);
        }

        // Preserve the original class and attendance records. Only payroll credit is adjusted.
        $credited = $batch->classSessions()->whereDate('session_date', '>=', $date)->whereDate('session_date', '<=', today())
            ->where('taught_by', $batch->teacher_id)->orderBy('id')->lockForUpdate()->pluck('id')->all();

        return ['effective_date' => $date, 'credited_sessions' => $credited, 'settlement' => 'batch_completion'];
    }

    /** Older classes lack a snapshot. Walk assignment changes backwards from the current teacher. */
    public static function teacherAtSession(Batch $batch, ClassSession $session, ?Collection $changes = null): ?int
    {
        if ($session->taught_by) {
            foreach ($changes ?? [] as $change) {
                if (in_array($session->id, $change->changes['credited_sessions'] ?? [], true)) {
                    return (int) $change->changes['after']['teacher_id'];
                }
            }

            return $session->taught_by;
        }
        if ($changes === null && $session->session_date->isToday()) {
            return $batch->teacher_id;
        }
        $at = $session->teaching_started_at ?? $session->session_date->copy()->setTimeFromTimeString($session->start_time?->format('H:i:s') ?? '00:00:00');
        $teacher = $batch->teacher_id;
        foreach ($changes ?? self::changes($batch) as $change) {
            $started = isset($change->changes['effective_date'])
                ? $session->session_date->toDateString() >= self::effectiveDate($change)
                : $change->created_at->lte($at);
            if ($started) {
                break;
            }
            $teacher = $change->changes['before']['teacher_id'] ?? null;
        }

        return $teacher;
    }

    /** Call inside the payroll transaction with the batch locked. */
    public function inputs(Batch $batch): array
    {
        $changes = self::changes($batch);
        $classes = $batch->classSessions()->where('status', 'completed')
            ->where(fn ($q) => $q->whereNull('teaching_status')->orWhere('teaching_status', 'taken'))
            ->orderBy('id')->lockForUpdate()->get()->map(fn ($session) => [
                'date' => $session->session_date->toDateString(),
                'teacher' => self::teacherAtSession($batch, $session, $changes),
            ]);
        $rows = [];
        foreach ($batch->enrollments()->whereIn('status', ['active', 'completed', 'dropped'])->orderBy('id')->lockForUpdate()->get() as $row) {
            $withdrawn = $row->status === 'dropped';
            $fee = $withdrawn ? $row->payableMinor() : 1;
            $paid = $withdrawn ? min($fee, Money::minor($row->net_paid)) : 1;
            if ($paid <= 0) {
                continue;
            }
            $start = $row->enrollment_date->toDateString();
            $end = $withdrawn ? $row->dropout_date?->toDateString() : null;
            if ($withdrawn && ! $end && $changes->isNotEmpty()) {
                throw ValidationException::withMessages(['batch_id' => 'A paid withdrawal has no withdrawal date. Review it before splitting earnings.']);
            }
            $counts = $classes->filter(fn ($class) => $class['date'] >= $start && (! $end || $class['date'] <= $end))
                ->countBy('teacher')->all();
            if (array_key_exists('', $counts)) {
                throw ValidationException::withMessages(['batch_id' => 'A completed class has no recorded teacher. Review the batch before payout.']);
            }
            if (! $counts) {
                // Keep existing single-teacher batches payable without inventing a split.
                if ($changes->contains(fn ($log) => ! empty($log->changes['before']['teacher_id'])
                    && self::effectiveDate($log) >= max($start, $batch->start_date->toDateString()) && (! $end || self::effectiveDate($log) <= $end))) {
                    throw ValidationException::withMessages(['batch_id' => 'Record the classes taught during this admission before splitting teacher pay.']);
                }
                $teacher = $batch->teacher_id;
                foreach ($changes as $log) {
                    if ($end && self::effectiveDate($log) > $end) {
                        $teacher = $log->changes['before']['teacher_id'] ?? null;
                    }
                }
                if (! $teacher) {
                    throw ValidationException::withMessages(['batch_id' => 'A teacher is required for batch payroll.']);
                }
                $counts = [$teacher => 0];
            }
            ksort($counts);
            $rows[] = ['enrollment' => $row->id, 'withdrawn' => $withdrawn, 'paid' => $paid, 'fee' => $fee, 'counts' => $counts];
        }

        return $rows;
    }

    public function calculate(array $rows): array
    {
        $ids = collect($rows)->flatMap(fn ($row) => array_keys($row['counts']))->unique();
        $teachers = User::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $shares = [];
        foreach ($rows as $row) {
            $total = array_sum($row['counts']);
            $denominator = BigInteger::of($row['fee'])->multipliedBy(max(1, $total));
            $weighted = BigInteger::zero();
            $allocated = 0;
            foreach ($row['counts'] as $id => $count) {
                $teacher = $teachers->get($id);
                if (! $teacher?->isTeacher()) {
                    throw ValidationException::withMessages(['batch_id' => 'Review the teacher assigned to each completed class.']);
                }
                if ($teacher->salary_type !== 'per_student') {
                    continue;
                }
                $rate = Money::minor($teacher->per_student_amount ?? '0');
                if (! $rate) {
                    throw ValidationException::withMessages(['batch_id' => 'Set the per-student rate for '.$teacher->name.'.']);
                }
                // Round cumulative shares so the final sum is exact even for thirds and different rates.
                $weighted = $weighted->plus(BigInteger::of($rate)->multipliedBy(max(1, $count))->multipliedBy($row['paid']));
                $rounded = $weighted->dividedBy($denominator, RoundingMode::HalfUp)->toInt();
                $amount = $rounded - $allocated;
                $allocated = $rounded;
                if (! $amount) {
                    continue;
                }
                $shares[$id] ??= ['rate' => $rate, 'amount' => 0, 'lines' => []];
                $shares[$id]['amount'] += $amount;
                $shares[$id]['lines'][] = [
                    'enrollment' => $row['enrollment'], 'withdrawn' => $row['withdrawn'],
                    'paid' => $row['paid'], 'fee' => $row['fee'], 'classes' => $count,
                    'total_classes' => $total, 'amount' => Money::decimal($amount),
                ];
            }
        }

        return $shares;
    }
}
