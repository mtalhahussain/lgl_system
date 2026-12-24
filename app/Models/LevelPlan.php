<?php

namespace App\Models;

use App\Services\EnrollmentService;
use Illuminate\Database\Eloquent\Model;

/**
 * A student's eligibility for consecutive levels (e.g. A1 to B1) at a package price fixed at registration.
 * Each level is admitted separately once the previous level's batch has completed.
 */
class LevelPlan extends Model
{
    use \App\Models\Concerns\BelongsToBranch;

    protected function inheritedBranchId(): ?int
    {
        return $this->student_id ? self::branchOf(User::class, $this->student_id) : null;
    }

    public const MODES = ['per_level' => 'Pay per level', 'package' => 'Full package installments', 'upfront' => 'Full price upfront'];

    public const STATUSES = ['active' => 'Active', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];

    protected $guarded = ['id', 'branch_id'];

    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'pending_admission_fee' => 'decimal:2', 'shares' => 'array', 'cancelled_at' => 'datetime'];
    }

    /** The whole package is one charge (paid at once or in installments), so later levels add no fee. */
    public function paysWholePackage(): bool
    {
        return $this->payment_mode !== 'per_level';
    }

    public function student()
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function enrollments()
    {
        return $this->hasMany(Enrollment::class);
    }

    /** Plan levels in order, e.g. ['A1', 'A2', 'B1']. */
    public function levels(): array
    {
        $levels = EnrollmentService::LEVELS;
        $from = array_search($this->from_level, $levels, true);
        $to = array_search($this->to_level, $levels, true);

        return array_slice($levels, $from, $to - $from + 1);
    }

    /** Current (non-transferred) admissions of this plan keyed by level. */
    public function admissions()
    {
        return $this->enrollments->where('status', '!=', 'transferred')
            ->keyBy(fn ($enrollment) => $enrollment->batch?->course?->level);
    }

    public function nextLevel(): ?string
    {
        $pending = $this->enrollments->first(fn ($row) => $row->batch_id === null && $row->status === 'active');
        if ($pending) {
            return $pending->batch->course->level;
        }
        $admitted = $this->admissions();

        return collect($this->levels())->first(fn ($level) => ! $admitted->has($level));
    }

    /** Active plan whose admitted levels are all completed and which still has a level left. */
    public function isNextDue(): bool
    {
        $admitted = $this->admissions();

        if ($this->status === 'active' && $this->enrollments->contains(fn ($row) => $row->batch_id === null && $row->status === 'active')) {
            return true;
        }

        return $this->status === 'active' && $this->nextLevel() !== null && $admitted->every(fn ($enrollment) => $enrollment->status === 'completed');
    }

    /** The withdrawn admission blocking an active plan, if any: rejoin it by transfer or cancel the plan. */
    public function withdrawnAdmission(): ?Enrollment
    {
        return $this->status === 'active' ? $this->admissions()->first(fn ($enrollment) => $enrollment->status === 'dropped') : null;
    }

    public function shareFor(string $level): string
    {
        return $this->shares[$level]['share'];
    }

    public function getLabelAttribute(): string
    {
        return $this->from_level.' to '.$this->to_level;
    }
}
