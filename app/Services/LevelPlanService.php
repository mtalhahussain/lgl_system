<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\EnrollmentCharge;
use App\Models\FeeRefund;
use App\Models\LevelPlan;
use App\Models\Setting;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LevelPlanService
{
    public function __construct(private EnrollmentService $enrollments) {}

    /**
     * Registers the plan, optionally together with the first level's admission. The package price is split across the
     * levels in proportion to their current normal fees; the last level takes the exact remainder.
     */
    public function start(int $studentId, ?int $batchId, string $targetLevel, int $priceMinor, string $mode, int $installments = 1,
        ?array $schedule = null, int $admissionMinor = 0, ?string $startLevel = null): ?Enrollment
    {
        if (! array_key_exists($mode, LevelPlan::MODES)) {
            throw ValidationException::withMessages(['plan_payment_mode' => 'Choose how the package price is paid.']);
        }

        return DB::transaction(function () use ($studentId, $batchId, $targetLevel, $priceMinor, $mode, $installments, $schedule, $admissionMinor, $startLevel) {
            $branchId = User::whereKey($studentId)->lockForUpdate()->firstOrFail()->branch_id; // fees of the student's branch
            $batch = $batchId ? Batch::with('course')->findOrFail($batchId) : null;
            $firstCourse = $batch?->course ?? Course::where('level', $startLevel)->where('is_active', true)->orderBy('id')->first();
            if (! $firstCourse) {
                throw ValidationException::withMessages(['plan_start_level' => 'Choose an active starting level.']);
            }
            if (LevelPlan::where('student_id', $studentId)->where('status', 'active')->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['multi_level' => 'This student already has an active multi-level plan.']);
            }
            $levels = EnrollmentService::LEVELS;
            $from = array_search($firstCourse->level, $levels, true);
            $to = array_search($targetLevel, $levels, true);
            if ($from === false || $to === false || $to <= $from) {
                throw ValidationException::withMessages(['plan_target_level' => 'Choose a target level after the starting level ('.$firstCourse->level.').']);
            }
            $courses = [];
            foreach (array_slice($levels, $from, $to - $from + 1) as $level) {
                $course = $level === $firstCourse->level ? $firstCourse
                    : Course::where('level', $level)->where('is_active', true)->orderBy('id')->first();
                if (! $course || Money::minor($course->feeFor($branchId)) <= 0) {
                    throw ValidationException::withMessages(['plan_target_level' => "Create an active {$level} level with a fee first."]);
                }
                $courses[$level] = $course;
            }
            $gross = array_map(fn ($course) => Money::minor($course->feeFor($branchId)), $courses);
            $grossTotal = array_sum($gross);
            if ($priceMinor <= 0 || $priceMinor > $grossTotal) {
                throw ValidationException::withMessages(['plan_price' => 'Package price must be positive and at most the normal fees total ('.Money::decimal($grossTotal).').']);
            }
            $shares = [];
            $left = $priceMinor;
            $last = array_key_last($gross);
            foreach ($gross as $level => $fee) {
                $share = $level === $last ? $left : intdiv($priceMinor * $fee, $grossTotal);
                if ($share <= 0) {
                    throw ValidationException::withMessages(['plan_price' => 'Each level must receive a positive share of the package price.']);
                }
                $left -= $share;
                $shares[$level] = ['course_id' => $courses[$level]->id, 'normal_fee' => Money::decimal($fee), 'share' => Money::decimal($share)];
            }
            $wholePackage = $mode !== 'per_level';
            if ($mode === 'package' && count($schedule ?? []) < 2) {
                throw ValidationException::withMessages(['schedule' => 'Enter at least two installment amounts and due dates.']);
            }
            $plan = LevelPlan::create(['student_id' => $studentId, 'course_name' => $firstCourse->name,
                'from_level' => $firstCourse->level, 'to_level' => $targetLevel, 'price' => Money::decimal($priceMinor),
                'payment_mode' => $mode, 'shares' => $shares, 'status' => 'active',
                'pending_admission_fee' => '0.00', 'created_by' => auth()->id()]);
            if ($batch) {
                $enrollment = $this->admit($plan, $batch->id, $installments, $schedule, $admissionMinor);
            } else {
                $share = Money::minor($plan->shareFor($firstCourse->level));
                if ($mode === 'per_level' && count($schedule ?? []) < 2) {
                    throw ValidationException::withMessages(['schedule' => 'Enter at least two installment amounts and due dates.']);
                }
                $enrollment = $this->enrollments->createUnassigned($studentId, $firstCourse->id,
                    $wholePackage ? Money::minor($firstCourse->feeFor($branchId)) : Money::minor($firstCourse->feeFor($branchId)) - $share,
                    $wholePackage ? null : $schedule, $admissionMinor);
                $enrollment->update(['level_plan_id' => $plan->id]);
            }
            if ($plan->paysWholePackage()) {
                $this->createPackageCharge($plan, $enrollment, $schedule);
            }
            AuditLog::create(['actor_id' => auth()->id(), 'action' => 'level_plan.created', 'subject_type' => 'level_plan',
                'subject_id' => $plan->id, 'changes' => ['price' => $plan->price, 'payment_mode' => $mode, 'shares' => $shares,
                    'admission_fee' => Money::decimal($admissionMinor), 'first_enrollment_id' => $enrollment?->id]]);

            return $enrollment;
        }, 3);
    }

    public function prepareBeforeBatch(LevelPlan $plan, ?array $schedule = null): Enrollment
    {
        return DB::transaction(function () use ($plan, $schedule) {
            $plan = LevelPlan::with('enrollments')->lockForUpdate()->findOrFail($plan->id);
            if ($plan->status !== 'active' || $plan->enrollments->isNotEmpty()) {
                throw ValidationException::withMessages(['plan' => 'This plan already has an admission or is no longer active.']);
            }
            if ($plan->payment_mode === 'per_level' && count($schedule ?? []) < 2) {
                throw ValidationException::withMessages(['schedule' => 'Enter at least two installment amounts and due dates.']);
            }
            $course = Course::where('is_active', true)->findOrFail($plan->shares[$plan->from_level]['course_id']);
            $wholePackage = $plan->paysWholePackage();
            $enrollment = $this->enrollments->createUnassigned($plan->student_id, $course->id,
                $wholePackage ? Money::minor($course->feeFor($plan->branch_id)) : Money::minor($course->feeFor($plan->branch_id)) - Money::minor($plan->shareFor($plan->from_level)),
                $wholePackage ? null : $schedule, Money::minor($plan->pending_admission_fee));
            $enrollment->update(['level_plan_id' => $plan->id]);
            if ($wholePackage) {
                $this->createPackageCharge($plan, $enrollment, $schedule);
            }
            $plan->update(['pending_admission_fee' => '0.00']);
            AuditLog::create(['actor_id' => auth()->id(), 'action' => 'level_plan.fees_prepared', 'subject_type' => 'level_plan',
                'subject_id' => $plan->id, 'changes' => ['enrollment_id' => $enrollment->id]]);

            return $enrollment;
        }, 3);
    }

    /** Admits the plan's next level after the previous level's batch has completed. */
    public function admitNext(LevelPlan $plan, int $batchId, int $installments = 1, ?array $schedule = null): Enrollment
    {
        return DB::transaction(function () use ($plan, $batchId, $installments, $schedule) {
            $plan = LevelPlan::with('enrollments.batch.course')->lockForUpdate()->findOrFail($plan->id);
            $unassigned = $plan->enrollments->first(fn ($row) => $row->batch_id === null && $row->status === 'active');
            if ($unassigned && $plan->status === 'active') {
                return $this->enrollments->assignBatch($unassigned, $batchId);
            }
            if (! $plan->isNextDue()) {
                throw ValidationException::withMessages(['batch_id' => 'The next level can be added only after the current level batch completes.']);
            }
            $first = $plan->enrollments->isEmpty();
            if ($first && $plan->payment_mode === 'per_level' && count($schedule ?? []) < 2) {
                throw ValidationException::withMessages(['schedule' => 'Enter at least two installment amounts and due dates for the first level.']);
            }
            $enrollment = $this->admit($plan, $batchId, $schedule ? count($schedule) : $installments, $schedule,
                $first ? Money::minor($plan->pending_admission_fee) : 0);
            if ($first && $plan->paysWholePackage()) {
                $this->createPackageCharge($plan, $enrollment, $schedule);
            }
            if ($first) {
                $plan->update(['pending_admission_fee' => '0.00']);
            }
            AuditLog::create(['actor_id' => auth()->id(), 'action' => 'level_plan.next_level', 'subject_type' => 'level_plan',
                'subject_id' => $plan->id, 'changes' => ['enrollment_id' => $enrollment->id, 'level' => $enrollment->batch->course->level]]);

            return $enrollment;
        }, 3);
    }

    /** One charge for the whole package; with package installments its agreed due dates are stored beside it. */
    private function createPackageCharge(LevelPlan $plan, Enrollment $enrollment, ?array $schedule): EnrollmentCharge
    {
        $charge = EnrollmentCharge::create(['enrollment_id' => $enrollment->id, 'type' => 'plan', 'amount' => $plan->price,
            'note' => $plan->label, 'created_by' => auth()->id(), 'created_at' => now()]);
        if ($plan->payment_mode === 'package') {
            foreach (app(FeeCalculatorService::class)->checkedSchedule($schedule ?? [], Money::minor($plan->price), today()) as $row) {
                $charge->installments()->create($row + ['created_at' => now()]);
            }
        }

        return $charge;
    }

    /** The whole-package charge of a plan, if any. */
    public function packageCharge(LevelPlan $plan): ?EnrollmentCharge
    {
        return $plan->paysWholePackage()
            ? EnrollmentCharge::with(['payments.reversal', 'refunds'])->where('type', 'plan')
                ->whereIn('enrollment_id', $plan->enrollments()->pluck('id'))->first()
            : null;
    }

    /** Value of the levels already admitted (current admissions), at their plan shares. */
    public function usedMinor(LevelPlan $plan): int
    {
        return $plan->admissions()->keys()->sum(fn ($level) => Money::minor($plan->shareFor($level)));
    }

    /** Most that can be refunded on cancelling an upfront plan: what was kept beyond the levels used. */
    public function refundableMinor(LevelPlan $plan): int
    {
        $charge = $this->packageCharge($plan);

        return $charge ? max(0, $charge->keptMinor() - $this->usedMinor($plan)) : 0;
    }

    /**
     * Stops future levels. For an upfront plan the package charge is reduced to the levels used, and an
     * optional refund (up to the amount paid beyond them) is recorded with its own slip.
     */
    public function cancel(LevelPlan $plan, string $reason, ?array $refund = null): LevelPlan
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['cancel_reason' => 'Provide a reason of 5–500 characters.']);
        }
        $refundMinor = Money::minor((string) ($refund['amount'] ?? '0'));

        return DB::transaction(function () use ($plan, $reason, $refund, $refundMinor) {
            $plan = LevelPlan::with('enrollments.batch.course')->lockForUpdate()->findOrFail($plan->id);
            if ($plan->status !== 'active') {
                throw ValidationException::withMessages(['cancel_reason' => 'Only active plans can be cancelled.']);
            }
            $charge = $this->packageCharge($plan);
            $feeRefund = null;
            $reduced = null;
            if ($charge) {
                Enrollment::lockForUpdate()->findOrFail($charge->enrollment_id);
                $used = $this->usedMinor($plan);
                // Keep any earlier, larger waiver.
                $reduced = Money::decimal(max(Money::minor($charge->reduced_amount ?? '0'), Money::minor($charge->amount) - $used));
                $charge->update(['reduced_amount' => $reduced]);
                $refundable = max(0, $charge->keptMinor() - $used);
                if ($refundMinor < 0 || $refundMinor > $refundable) {
                    throw ValidationException::withMessages(['refund_amount' => 'Refund can be at most '.currency_format(Money::decimal($refundable)).'.']);
                }
                if ($refundMinor > 0) {
                    if (! array_key_exists($refund['method'] ?? '', PaymentService::REFUND_METHODS)
                        || ! preg_match('/^[A-Za-z0-9_-]{16,64}$/D', (string) ($refund['submission_key'] ?? ''))) {
                        throw ValidationException::withMessages(['refund_method' => 'Choose how the refund was paid.']);
                    }
                    $enrollment = $charge->enrollment()->with(['student', 'batch.course'])->first();
                    $feeRefund = FeeRefund::create(['enrollment_id' => $enrollment->id, 'enrollment_charge_id' => $charge->id,
                        'amount' => Money::decimal($refundMinor), 'method' => $refund['method'], 'reason' => $reason,
                        'refunded_at' => now(), 'refunded_by' => auth()->id(), 'voucher_number' => \App\Models\Branch::receiptPrefix($enrollment->branch_id).'RFD-'.Str::ulid(),
                        'submission_key' => $refund['submission_key'], 'payload_hash' => hash('sha256', json_encode([$plan->id, $refundMinor, $refund['method']])),
                        'created_at' => now(), 'slip_details' => ['branch' => \App\Models\Branch::receiptDetails($enrollment->branch_id), 'student_name' => $enrollment->student->name, 'student_reference' => $enrollment->student->student_id,
                            'batch_name' => $enrollment->batch->name, 'course_name' => $enrollment->batch->course->name, 'charge_label' => $charge->label,
                            'plan' => $plan->label, 'institute_name' => institute_name(),
                            'currency_code' => Setting::get('currency_code', 'PKR'), 'timezone' => config('app.timezone')]]);
                }
            } elseif ($refundMinor > 0) {
                throw ValidationException::withMessages(['refund_amount' => 'Only whole-package plans have a package payment to refund.']);
            }
            $plan->update(['status' => 'cancelled', 'cancel_reason' => $reason, 'cancelled_at' => now()]);
            AuditLog::create(['actor_id' => auth()->id(), 'action' => 'level_plan.cancelled', 'subject_type' => 'level_plan',
                'subject_id' => $plan->id, 'reason' => $reason, 'changes' => ['status' => 'cancelled', 'charge_reduced_by' => $reduced,
                    'refund' => $feeRefund ? ['id' => $feeRefund->id, 'amount' => $feeRefund->amount, 'voucher_number' => $feeRefund->voucher_number] : null]]);

            return $plan;
        }, 3);
    }

    /** After a batch completes: close finished plans and tell Admins which students are ready for the next level. */
    public function batchCompleted(Batch $batch): void
    {
        $plans = LevelPlan::with(['student:id,name', 'enrollments.batch.course'])->where('status', 'active')
            ->whereHas('enrollments', fn ($query) => $query->where('batch_id', $batch->id)->where('status', 'completed'))->get();
        $ready = [];
        foreach ($plans as $plan) {
            if ($plan->nextLevel() === null && $plan->admissions()->every(fn ($row) => $row->status === 'completed')) {
                $plan->update(['status' => 'completed']);
            } elseif ($plan->isNextDue()) {
                $ready[] = $plan->student?->name;
            }
        }
        if ($ready) {
            app(NotificationService::class)->toAdmins(['type' => 'level_plan', 'icon' => 'fa-layer-group', 'level' => 'info',
                'title' => 'Next level due', 'body' => count($ready).' multi-level student(s) from '.$batch->name.' are ready for the next level: '
                    .implode(', ', array_slice(array_filter($ready), 0, 5)).(count($ready) > 5 ? '…' : '').'.',
                'url' => route('level-plans.index', ['status' => 'due'])]);
        }
    }

    private function admit(LevelPlan $plan, int $batchId, int $installments, ?array $schedule = null, int $admissionMinor = 0): Enrollment
    {
        $batch = Batch::with('course')->findOrFail($batchId);
        $level = $batch->course->level;
        if ($level !== $plan->nextLevel()) {
            throw ValidationException::withMessages(['batch_id' => 'Choose a '.$plan->nextLevel().' batch for this plan.']);
        }
        $gross = Money::minor($batch->course->feeFor($batch->branch_id));
        $share = Money::minor($plan->shareFor($level));
        $wholePackage = $plan->paysWholePackage();
        if (! $wholePackage && $share > $gross) {
            throw ValidationException::withMessages(['batch_id' => "The {$level} level fee is now below this plan's share. Update the level fee first."]);
        }
        try {
            // Whole-package plans are paid through one package charge, so each level agreement is fully discounted.
            $enrollment = $this->enrollments->enrollStudent($plan->student_id, $batch->id, 0, $wholePackage ? 1 : $installments,
                $wholePackage ? null : $schedule, $wholePackage ? $gross : $gross - $share, null, $admissionMinor);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['batch_id' => $exception->getMessage()]);
        }
        $enrollment->update(['level_plan_id' => $plan->id]);
        $plan->unsetRelation('enrollments');

        return $enrollment;
    }
}
