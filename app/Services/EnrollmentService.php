<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use Carbon\Carbon;

class EnrollmentService
{
    public function details(Enrollment $enrollment): array
    {
        $enrollment->loadMissing(['batch.course', 'feeInstallments', 'transferredToBatch', 'payments.reversal', 'refunds', 'charges.payments.reversal', 'charges.refunds', 'charges.installments']);
        $transferBatches = collect();
        if (in_array($enrollment->status, ['active', 'dropped'], true) && (can_route('enrollments.transfer') || can_route('enrollments.correct-batch'))) {
            $transferBatches = Batch::with(['teacher:id,name', 'schedules'])->withCount('activeEnrollments')
                ->when(! $enrollment->batch_id && $enrollment->level_plan_id,
                    fn ($query) => $query->whereHas('course', fn ($course) => $course->where('level', $enrollment->batch->course->level)),
                    fn ($query) => $query->where('course_id', $enrollment->batch->course_id))
                ->whereIn('status', ['upcoming', 'ongoing'])
                ->whereDoesntHave('enrollments', fn ($query) => $query->where('student_id', $enrollment->student_id))
                ->orderBy('name')->get()
                ->filter(fn ($batch) => $batch->active_enrollments_count < $batch->max_students);
        }

        return compact('enrollment', 'transferBatches');
    }

    public function createUnassigned(int $studentId, int $courseId, int $discountMinor, ?array $schedule, int $admissionMinor = 0): Enrollment
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($studentId, $courseId, $discountMinor, $schedule, $admissionMinor) {
            $student = User::students()->where('is_active', true)->lockForUpdate()->findOrFail($studentId);
            $course = Course::where('is_active', true)->lockForUpdate()->findOrFail($courseId);
            $fee = $course->feeFor($student->branch_id); // level fee of the student's branch
            $gross = \App\Support\Money::minor($fee);
            if ($discountMinor < 0 || $discountMinor > $gross) {
                throw \Illuminate\Validation\ValidationException::withMessages(['discount_amount' => 'Discount cannot exceed the level fee.']);
            }
            if ($admissionMinor < 0 || $admissionMinor > 9999999999 || ($admissionMinor && $student->enrollments()->exists())) {
                throw \Illuminate\Validation\ValidationException::withMessages(['admission_fee' => 'Admission fee is only available on the first admission.']);
            }
            if ($student->enrollments()->whereNull('batch_id')->where('course_id', $courseId)->where('status', 'active')->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['course_id' => 'An admission is already awaiting a batch for this level.']);
            }
            $enrollment = Enrollment::create(['student_id' => $studentId, 'course_id' => $courseId, 'batch_id' => null,
                'enrollment_date' => today(), 'status' => 'active', 'total_fee' => $fee,
                'discount_amount' => \App\Support\Money::decimal($discountMinor), 'paid_amount' => 0]);
            if ($schedule !== null) {
                $this->feeCalculator->createCustomInstallments($enrollment->id, $schedule);
            } else {
                $this->feeCalculator->createInstallments($enrollment->id, 1);
            }
            if ($admissionMinor > 0) {
                \App\Models\EnrollmentCharge::create(['enrollment_id' => $enrollment->id, 'type' => 'admission',
                    'amount' => \App\Support\Money::decimal($admissionMinor), 'created_by' => auth()->id(), 'created_at' => now()]);
            }
            \App\Models\AuditLog::create(['actor_id' => auth()->id(), 'action' => 'enrollment.awaiting_batch',
                'subject_type' => 'enrollment', 'subject_id' => $enrollment->id,
                'changes' => ['course_id' => $courseId, 'admission_fee' => \App\Support\Money::decimal($admissionMinor)]]);
            return $enrollment;
        });
    }

    public function assignBatch(Enrollment $enrollment, int $batchId): Enrollment
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($enrollment, $batchId) {
            if ($enrollment->level_plan_id) {
                \App\Models\LevelPlan::whereKey($enrollment->level_plan_id)->lockForUpdate()->firstOrFail();
            }
            $batch = Batch::with('course')->lockForUpdate()->findOrFail($batchId);
            $row = Enrollment::lockForUpdate()->findOrFail($enrollment->id);
            $student = User::lockForUpdate()->findOrFail($row->student_id);
            if ($row->batch_id !== null || $row->status !== 'active' || ! $student->is_active
                || ! in_array($batch->status, ['upcoming', 'ongoing'], true) || ! $batch->course->is_active
                || ($row->level_plan_id ? $batch->course->level !== Course::findOrFail($row->course_id)->level : (int) $batch->course_id !== (int) $row->course_id) || ! $batch->hasCapacity()
                || Enrollment::where('student_id', $row->student_id)->where('batch_id', $batchId)->exists()
                || ($row->level_plan_id && $row->levelPlan->status !== 'active')) {
                throw \Illuminate\Validation\ValidationException::withMessages(['batch_id' => 'Choose an available batch of the saved level for this unassigned active admission.']);
            }
            $row->update(['batch_id' => $batchId]);
            \App\Models\AuditLog::create(['actor_id' => auth()->id(), 'action' => 'enrollment.batch_assigned',
                'subject_type' => 'enrollment', 'subject_id' => $row->id, 'changes' => ['before' => null, 'batch_id' => $batchId]]);
            return $row->load('batch.course');
        });
    }

    /** CEFR order; a package covers 2-4 consecutive levels. */
    public const LEVELS = ['A1', 'A2', 'B1', 'B2', 'C1', 'C2'];

    private $feeCalculator;

    public function __construct(FeeCalculatorService $feeCalculator)
    {
        $this->feeCalculator = $feeCalculator;
    }

    /**
     * Enroll a student in a batch
     */
    public function enrollStudent($studentId, $batchId, $discountPercentage = 0, $installments = 1, ?array $schedule = null,
        ?int $discountMinor = null, $scheduleStart = null, int $admissionMinor = 0)
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($studentId, $batchId, $discountPercentage, $installments, $schedule, $discountMinor, $scheduleStart, $admissionMinor) {
            $batch = Batch::with('course')->lockForUpdate()->findOrFail($batchId);
            $student = User::students()->where('is_active', true)->lockForUpdate()->findOrFail($studentId);
            if ($admissionMinor < 0 || $admissionMinor > 9999999999 || ($admissionMinor && $student->enrollments()->lockForUpdate()->first())) {
                throw \Illuminate\Validation\ValidationException::withMessages(['admission_fee' => 'Admission fee is only available on the first admission.']);
            }
            if (! in_array($batch->status, ['upcoming', 'ongoing'], true) || ! $batch->course->is_active) {
                throw new \InvalidArgumentException('Batch or level is not open for enrollment.');
            }
            if (! $batch->hasCapacity()) {
                throw new \InvalidArgumentException('Batch is full. No available spots.');
            }
            if (Enrollment::where('batch_id', $batch->id)->where('student_id', $student->id)->exists()) {
                throw new \InvalidArgumentException('Student already has an enrollment in batch "'.$batch->name.'".');
            }
            $structure = $this->feeCalculator->calculateFeeStructure($batch->course_id, $discountPercentage, $schedule === null ? $installments : count($schedule), $batch->branch_id);
            if ($discountMinor !== null && ($discountMinor < 0 || $discountMinor > \App\Support\Money::minor($structure['original_fee']))) {
                throw new \InvalidArgumentException('Discount amount cannot exceed the level fee.');
            }
            $enrollment = Enrollment::create([
                'batch_id' => $batch->id, 'student_id' => $student->id, 'enrollment_date' => now(),
                'status' => 'active', 'total_fee' => $structure['original_fee'],
                // A package passes its exact allocated discount instead of a percentage.
                'discount_amount' => $discountMinor === null ? $structure['discount_amount'] : \App\Support\Money::decimal($discountMinor),
                'paid_amount' => 0,
            ]);
            if ($admissionMinor > 0) {
                // Collected on its own receipt, never through the level installments.
                \App\Models\EnrollmentCharge::create(['enrollment_id' => $enrollment->id, 'type' => 'admission',
                    'amount' => \App\Support\Money::decimal($admissionMinor), 'created_by' => auth()->id(), 'created_at' => now()]);
            }
            if ($schedule === null) {
                $this->feeCalculator->createInstallments($enrollment->id, $installments, $scheduleStart);
            } else {
                $this->feeCalculator->createCustomInstallments($enrollment->id, $schedule);
            }
            \App\Models\AuditLog::create(['actor_id' => auth()->id(), 'action' => 'enrollment.created',
                'subject_type' => 'enrollment', 'subject_id' => $enrollment->id,
                'changes' => ['batch_id' => $batch->id, 'admission_fee' => \App\Support\Money::decimal($admissionMinor), 'total_fee' => $enrollment->total_fee, 'discount_amount' => $enrollment->discount_amount]]);

            return $enrollment->load(['student', 'batch.course', 'feeInstallments']);
        });
    }

    /**
     * Sell a multi-level package (2-4 consecutive CEFR levels, e.g. A1+A2 or A1 to B2) at an Admin-entered price.
     * The price is split across modules in proportion to their normal fees; the last module takes the exact remainder.
     * Plan "full": the whole price is received now and posted to each module ledger.
     * Plan "installments": each module's share is due in equal monthly installments from that module's start; nothing is posted now.
     */
    public function enrollPackage(int $studentId, array $batchIds, string $price, string $plan, int $installments,
        ?string $method, string $key, User $actor, ?string $reference = null): \App\Models\EnrollmentPackage
    {
        abort_unless($actor->actsAsAdmin() && $actor->is_active, 403);
        $batchIds = array_values($batchIds);
        \Illuminate\Support\Facades\Validator::make(compact('batchIds', 'price', 'plan', 'installments', 'method', 'key', 'reference'), [
            'batchIds' => 'required|array|min:2|max:4', 'batchIds.*' => 'required|integer|distinct',
            'price' => 'required|decimal:0,2|gt:0|max:99999999.99', 'plan' => 'required|in:full,installments',
            'installments' => $plan === 'full' ? 'required|integer|in:1' : 'required|integer|min:2|max:12',
            'method' => $plan === 'full' ? 'required|in:cash,bank,card,jazzcash,easypaisa,online' : 'nullable|prohibited',
            'key' => ['required', 'regex:/^[A-Za-z0-9_-]{16,64}$/D'], 'reference' => 'nullable|string|max:255',
        ], ['batchIds.min' => 'Choose batches for at least two levels.', 'batchIds.*.distinct' => 'Choose a different batch for each level.'])->validate();
        $total = \App\Support\Money::minor($price);
        $payload = hash('sha256', json_encode([$studentId, array_map('intval', $batchIds), $total, $plan, $installments, $method, $reference, $actor->id]));

        try {
            return \Illuminate\Support\Facades\DB::transaction(function () use ($studentId, $batchIds, $total, $plan, $installments, $method, $key, $actor, $reference, $payload) {
                // Batch order matches the transfer lock order; serialize package retries for the same student.
                $locked = Batch::whereIn('id', $batchIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $student = User::lockForUpdate()->findOrFail($studentId);
                $existing = \App\Models\EnrollmentPackage::where('submission_key', $key)->first();
                if ($existing) {
                    return $this->replayPackage($existing, $payload);
                }
                $batches = array_map(fn ($id) => $locked->get((int) $id), $batchIds);
                if (in_array(null, $batches, true)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['batch_ids' => 'Selected batch was not found.']);
                }
                $courses = Course::whereIn('id', array_map(fn ($batch) => $batch->course_id, $batches))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                foreach ($batches as $index => $batch) {
                    $batch->setRelation('course', $courses->get($batch->course_id));
                    if ($index === 0) {
                        continue;
                    }
                    $previous = $batches[$index - 1];
                    $position = array_search($previous->course->level, self::LEVELS, true);
                    $expected = $position === false ? null : (self::LEVELS[$position + 1] ?? null);
                    if ($batch->course->level !== $expected) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['batch_ids' => 'Package levels must follow each other without gaps (for example A1, A2, B1).']);
                    }
                    if (! $previous->end_date || ! $batch->start_date || $batch->start_date->lte($previous->end_date)) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['batch_ids' => "The {$previous->course->level} batch needs an end date and the {$batch->course->level} batch must start after it ends."]);
                    }
                }
                $gross = array_map(fn ($batch) => \App\Support\Money::minor($batch->course->feeFor($batch->branch_id)), $batches);
                $grossTotal = array_sum($gross);
                if (min($gross) <= 0) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['batch_ids' => 'Every level needs a positive normal level fee.']);
                }
                if ($total > $grossTotal) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['price' => 'Package price cannot be more than the normal fees total ('.\App\Support\Money::decimal($grossTotal).').']);
                }
                $nets = [];
                foreach (array_slice($gross, 0, -1) as $fee) {
                    $nets[] = intdiv($total * $fee + intdiv($grossTotal, 2), $grossTotal);
                }
                $nets[] = $total - array_sum($nets);
                if (min($nets) <= 0) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['price' => 'Each level must receive a positive share of the package price.']);
                }
                $modules = [];
                foreach ($batches as $index => $batch) {
                    // Reuse admission capacity, duplicate, student and course eligibility checks.
                    $start = $plan === 'full' ? null : max(today(), $batch->start_date->copy())->toDateString();
                    $enrollment = $this->enrollStudent($studentId, $batch->id, 0, $installments, null, $gross[$index] - $nets[$index], $start);
                    $payment = $plan === 'full' ? app(PaymentService::class)->pay($enrollment->id, \App\Support\Money::decimal($nets[$index]),
                        $method, hash('sha256', 'package:'.$key.':'.$index), $actor, $reference) : null;
                    $modules[] = ['enrollment_id' => $enrollment->id, 'payment_id' => $payment?->id,
                        'receipt_number' => $payment?->receipt_number, 'course' => $batch->course->name,
                        'level' => $batch->course->level, 'batch' => $batch->name,
                        'start_date' => $batch->start_date->toDateString(), 'end_date' => $batch->end_date?->toDateString(),
                        'gross' => \App\Support\Money::decimal($gross[$index]),
                        'discount' => $enrollment->discount_amount, 'amount' => \App\Support\Money::decimal($nets[$index]),
                        'installments' => $enrollment->feeInstallments->map(fn ($row) => ['due_date' => $row->due_date->toDateString(), 'amount' => $row->amount])->all()];
                }
                $package = \App\Models\EnrollmentPackage::create(['student_id' => $studentId, 'received_by' => $actor->id,
                    'amount' => \App\Support\Money::decimal($total), 'method' => $plan === 'full' ? $method : 'installments', 'reference' => $reference,
                    'receipt_number' => \App\Models\Branch::receiptPrefix($student->branch_id).'PKG-'.\Illuminate\Support\Str::ulid(), 'submission_key' => $key,
                    'payload_hash' => $payload, 'created_at' => now(),
                    'receipt_details' => ['student_name' => $student->name, 'student_reference' => $student->student_id,
                        'institute_name' => institute_name(), 'branch' => \App\Models\Branch::receiptDetails($student->branch_id), 'currency_code' => \App\Models\Setting::get('currency_code', 'PKR'),
                        'timezone' => config('app.timezone'), 'plan' => $plan, 'installments' => $installments,
                        'gross_total' => \App\Support\Money::decimal($grossTotal), 'discount_total' => \App\Support\Money::decimal($grossTotal - $total),
                        'modules' => $modules]]);
                Enrollment::whereIn('id', array_column($modules, 'enrollment_id'))->update(['enrollment_package_id' => $package->id]);
                \App\Models\AuditLog::create(['actor_id' => $actor->id, 'action' => 'enrollment.package_created',
                    'subject_type' => 'enrollment_package', 'subject_id' => $package->id,
                    'changes' => ['receipt_number' => $package->receipt_number, 'amount' => $package->amount, 'plan' => $plan, 'modules' => $modules]]);

                return $package;
            }, 3);
        } catch (\InvalidArgumentException $exception) {
            throw \Illuminate\Validation\ValidationException::withMessages(['package' => $exception->getMessage()]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $exception) {
            $existing = \App\Models\EnrollmentPackage::where('submission_key', $key)->first();
            if (! $existing) {
                throw $exception;
            }

            return $this->replayPackage($existing, $payload);
        }
    }

    private function replayPackage(\App\Models\EnrollmentPackage $package, string $payload): \App\Models\EnrollmentPackage
    {
        if (! hash_equals($package->payload_hash, $payload)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['submission_key' => 'Submission key was already used for different package details.']);
        }

        return $package;
    }

    /**
     * Transfer a student to a different batch
     */
    public function transferStudent($enrollmentId, $newBatchId, $transferDate = null, ?string $correctionReason = null, ?string $transferReason = null, ?int $expectedBatch = null, string $expectedStatus = 'active', int $chargeMinor = 0)
    {
        if (Enrollment::findOrFail($enrollmentId)->batch_id === null) {
            throw new \InvalidArgumentException('Assign the first batch using Assign batch.');
        }
        $sourceBatch = $expectedBatch ?? Enrollment::findOrFail($enrollmentId)->batch_id;
        if ($chargeMinor < 0 || $chargeMinor > 9999999999) {
            throw new \InvalidArgumentException('Transfer charge must be between 0 and 99,999,999.99.');
        }

        return \Illuminate\Support\Facades\DB::transaction(function () use ($enrollmentId, $newBatchId, $transferDate, $correctionReason, $transferReason, $sourceBatch, $expectedStatus, $chargeMinor) {
            $lockedBatches = Batch::whereIn('id', [$sourceBatch, $newBatchId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = Enrollment::lockForUpdate()->findOrFail($enrollmentId);
            $target = $lockedBatches->get($newBatchId);
            if ((int) $source->batch_id !== (int) $sourceBatch) {
                throw new \InvalidArgumentException('The student has already changed batches. Reload the profile.');
            }
            $rejoining = $source->status === 'dropped';
            if ($source->status !== $expectedStatus || ! in_array($source->status, ['active', 'dropped'], true)
                || ($rejoining && ($correctionReason !== null || ! $source->dropout_date || ! $source->student->is_active))) {
                throw new \InvalidArgumentException('Admission status changed or student is inactive. Reload the profile.');
            }
            if (! $target || $source->batch_id === $target->id
                || $source->batch->course_id !== $target->course_id || ! in_array($target->status, ['upcoming', 'ongoing'], true)
                || ! $target->hasCapacity() || Enrollment::where('batch_id', $target->id)->where('student_id', $source->student_id)->exists()) {
                throw new \InvalidArgumentException('Choose an available same-level batch with no prior admission for this student.');
            }
            if ($chargeMinor > 0 && ($correctionReason !== null || $rejoining || $source->enrollment_package_id || $source->level_plan_id)) {
                throw new \InvalidArgumentException('No transfer charge applies to batch corrections, withdrawn or package admissions.');
            }
            $keepLedger = $source->payments()->exists() || $source->chargePayments()->exists() || $source->refunds()->exists() || $source->enrollment_package_id;
            if ($correctionReason !== null && ($keepLedger || $source->feeInstallments()->whereIn('status', ['paid', 'cancelled'])->exists())) {
                throw new \InvalidArgumentException('Batch correction requires an unpaid individual admission without payment history.');
            }
            app(PaymentService::class)->assertReconciled($source);
            if ($correctionReason !== null) {
                if (mb_strlen(trim($correctionReason)) < 5 || mb_strlen(trim($correctionReason)) > 500) {
                    throw new \InvalidArgumentException('Provide a correction reason between 5 and 500 characters.');
                }
                if (! $target->course->is_active || $source->enrollment_package_id || $source->refunds()->exists()
                    || \App\Support\Money::minor($source->refunded_amount ?? 0) !== 0
                    || \App\Models\Attendance::where('student_id', $source->student_id)
                        ->whereHas('classSession', fn ($q) => $q->whereIn('batch_id', [$source->batch_id, $target->id]))->exists()
                    || \App\Models\StudentExamResult::where('student_id', $source->student_id)
                        ->whereHas('batchExam', fn ($q) => $q->whereIn('batch_id', [$source->batch_id, $target->id]))->exists()
                    || \App\Models\StudentCertificate::where('student_id', $source->student_id)
                        ->where('level', $source->batch->course->level)->exists()) {
                    throw new \InvalidArgumentException('Batch correction requires an individual enrollment without attendance, exam results or refunds.');
                }
            }
            $date = $transferDate ? Carbon::parse($transferDate)->startOfDay() : today();
            if ($rejoining && $date->lt($source->dropout_date)) {
                throw new \InvalidArgumentException('Transfer date cannot be before withdrawal.');
            }
            if ($date->lt($source->enrollment_date) || $date->gt(today())) {
                throw new \InvalidArgumentException('Transfer date must be between admission date and today.');
            }
            if ($correctionReason === null) {
                // Serialize the cutover with attendance marking, which locks the class session.
                $sessions = $source->batch->classSessions()->where('session_date', '>=', $date->toDateString())
                    ->where('session_date', '<=', today()->toDateString())->lockForUpdate()->pluck('id');
                if (\App\Models\Attendance::whereIn('class_session_id', $sessions)->where('student_id', $source->student_id)->lockForUpdate()->first()) {
                    throw new \InvalidArgumentException('Choose a date after the last recorded attendance in the previous batch.');
                }
            }
            $transfer = ['status' => 'transferred', 'transfer_date' => $date, 'transferred_to_batch_id' => $target->id];
            if ($keepLedger || $source->charges()->exists()) {
                // Keep the agreement ID stable for immutable payments, refunds, package links and reversals.
                $history = $source->only(['student_id', 'batch_id', 'enrollment_date', 'total_fee', 'discount_amount', 'transferred_from_enrollment_id', 'dropout_date', 'dropout_reason']);
                $source->update(['batch_id' => $target->id, 'enrollment_date' => $correctionReason !== null ? $source->enrollment_date : $date, 'transferred_from_enrollment_id' => null,
                    'status' => 'active', 'dropout_date' => null, 'dropout_reason' => null]);
                $previous = Enrollment::create($history + $transfer);
                $source->update(['transferred_from_enrollment_id' => $previous->id]);
                $new = $source->unsetRelation('batch');
            } else {
                $previous = $source;
                $new = Enrollment::create(['student_id' => $source->student_id, 'batch_id' => $target->id,
                    'enrollment_date' => $correctionReason !== null ? $source->enrollment_date : $date, 'status' => 'active', 'total_fee' => $source->total_fee,
                    'discount_amount' => $source->discount_amount, 'paid_amount' => 0, 'transferred_from_enrollment_id' => $source->id,
                    'level_plan_id' => $source->level_plan_id]);
                $source->feeInstallments()->update(['enrollment_id' => $new->id]);
                $source->update($transfer);
            }
            $charge = $chargeMinor > 0 ? \App\Models\EnrollmentCharge::create(['enrollment_id' => $new->id, 'type' => 'transfer',
                'amount' => \App\Support\Money::decimal($chargeMinor), 'note' => $transferReason, 'created_by' => auth()->id(), 'created_at' => now()]) : null;
            \App\Models\AuditLog::create(['actor_id' => auth()->id(), 'action' => 'enrollment.transferred',
                'subject_type' => 'enrollment', 'subject_id' => $previous->id, 'reason' => $transferReason,
                'changes' => ['target_enrollment_id' => $new->id, 'from_batch_id' => $sourceBatch,
                    'to_batch_id' => $target->id, 'transfer_date' => $date->toDateString(), 'previous_status' => $expectedStatus,
                    'transfer_charge' => $charge?->amount, 'charge_id' => $charge?->id]]);
            if ($correctionReason !== null) {
                \App\Models\AuditLog::create(['actor_id' => auth()->id(), 'action' => 'enrollment.batch_corrected',
                    'subject_type' => 'enrollment', 'subject_id' => $previous->id, 'reason' => trim($correctionReason),
                    'changes' => ['from_batch_id' => $sourceBatch, 'to_batch_id' => $target->id, 'target_enrollment_id' => $new->id]]);
            }

            return $new;
        }, 3);
    }

    /**
     * Drop a student from a batch
     */
    public function dropStudent($enrollmentId, $dropDate = null, $reason = null, $refundAmount = 0)
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($enrollmentId, $dropDate, $reason, $refundAmount) {
            $enrollment = Enrollment::lockForUpdate()->findOrFail($enrollmentId);
            $date = $dropDate ? Carbon::parse($dropDate)->startOfDay() : today();
            if ($enrollment->status !== 'active' || $date->lt($enrollment->enrollment_date) || $date->gt(today())) {
                throw new \InvalidArgumentException('Withdrawal requires an active enrollment and a date between admission and today.');
            }
            if ($refundAmount > 0 || strlen(trim((string) $reason)) < 5) {
                throw new \InvalidArgumentException('Provide a withdrawal reason. Automated refunds are not supported.');
            }
            $enrollment->update(['status' => 'dropped', 'dropout_date' => $date, 'dropout_reason' => trim($reason)]);
            \App\Models\AuditLog::create(['actor_id' => auth()->id(), 'action' => 'enrollment.withdrawn',
                'subject_type' => 'enrollment', 'subject_id' => $enrollment->id, 'reason' => trim($reason)]);

            return $enrollment;
        });
    }

    /**
     * Complete a student's course
     */
    public function completeEnrollment($enrollmentId, $completionDate = null)
    {
        $enrollment = Enrollment::findOrFail($enrollmentId);
        $completionDate = $completionDate ? Carbon::parse($completionDate) : now();

        if ($enrollment->status !== 'active') {
            throw new \Exception('Can only complete active enrollments.');
        }

        // Check if there are outstanding payments
        $outstandingAmount = $enrollment->remaining_fee;
        if ($outstandingAmount > 0) {
            throw new \Exception("Cannot complete enrollment with outstanding fee: {$outstandingAmount}");
        }

        $enrollment->update([
            'status' => 'completed',
            'notes' => $enrollment->notes."\nCompleted on {$completionDate->format('Y-m-d')}",
        ]);

        return $enrollment;
    }

    /**
     * Get enrollment statistics
     */
    public function getEnrollmentStats($batchId = null, $startDate = null, $endDate = null)
    {
        $query = Enrollment::query();

        if ($batchId) {
            $query->where('batch_id', $batchId);
        }

        if ($startDate) {
            $query->whereDate('enrollment_date', '>=', $startDate);
        }

        if ($endDate) {
            $query->whereDate('enrollment_date', '<=', $endDate);
        }

        $enrollments = $query->get();

        return [
            'total_enrollments' => $enrollments->count(),
            'active_enrollments' => $enrollments->where('status', 'active')->count(),
            'completed_enrollments' => $enrollments->where('status', 'completed')->count(),
            'dropped_enrollments' => $enrollments->where('status', 'dropped')->count(),
            'transferred_enrollments' => $enrollments->where('status', 'transferred')->count(),
            'total_revenue' => $enrollments->sum('paid_amount'),
            'pending_revenue' => $enrollments->sum(function ($enrollment) {
                return $enrollment->remaining_fee;
            }),
            'average_fee_per_enrollment' => $enrollments->avg('total_fee'),
            'completion_rate' => $enrollments->count() > 0 ?
                ($enrollments->where('status', 'completed')->count() / $enrollments->count()) * 100 : 0,
            'dropout_rate' => $enrollments->count() > 0 ?
                ($enrollments->where('status', 'dropped')->count() / $enrollments->count()) * 100 : 0,
        ];
    }

    /**
     * Get batch utilization report
     */
    public function getBatchUtilizationReport($courseId = null, $status = null)
    {
        $query = Batch::with(['course', 'activeEnrollments']);

        if ($courseId) {
            $query->where('course_id', $courseId);
        }

        if ($status) {
            $query->where('status', $status);
        }

        $batches = $query->get();

        $report = [];

        foreach ($batches as $batch) {
            $currentEnrollments = $batch->getCurrentEnrollmentCount();
            $utilizationRate = ($currentEnrollments / $batch->max_students) * 100;

            $report[] = [
                'batch_id' => $batch->id,
                'batch_name' => $batch->name,
                'course' => $batch->course->name.' - '.$batch->course->level,
                'teacher' => $batch->teacher?->name ?? 'Not assigned',
                'max_capacity' => $batch->max_students,
                'current_enrollments' => $currentEnrollments,
                'available_spots' => $batch->available_spots,
                'utilization_rate' => $utilizationRate,
                'status' => $batch->status,
                'start_date' => $batch->start_date,
                'end_date' => $batch->end_date,
            ];
        }

        return [
            'batches' => $report,
            'summary' => [
                'total_batches' => count($report),
                'average_utilization' => count($report) > 0 ?
                    array_sum(array_column($report, 'utilization_rate')) / count($report) : 0,
                'fully_utilized_batches' => count(array_filter($report, function ($batch) {
                    return $batch['utilization_rate'] >= 100;
                })),
                'underutilized_batches' => count(array_filter($report, function ($batch) {
                    return $batch['utilization_rate'] < 80;
                })),
            ],
        ];
    }

    /**
     * Generate attendance report for a student
     */
    public function getStudentAttendanceReport($studentId, $batchId = null)
    {
        $enrollmentsQuery = Enrollment::where('student_id', $studentId);

        if ($batchId) {
            $enrollmentsQuery->where('batch_id', $batchId);
        }

        $enrollments = $enrollmentsQuery->with(['batch.course', 'batch.classeSessions.attendances'])
            ->get();

        $report = [];

        foreach ($enrollments as $enrollment) {
            $attendanceStats = \App\Models\Attendance::getAttendanceStats($studentId, $enrollment->batch_id);

            $report[] = [
                'enrollment_id' => $enrollment->id,
                'batch_name' => $enrollment->batch->name,
                'course' => $enrollment->batch->course->name.' - '.$enrollment->batch->course->level,
                'enrollment_status' => $enrollment->status,
                'attendance_stats' => $attendanceStats,
                'sessions_held' => $enrollment->batch->classeSessions()->where('status', 'completed')->count(),
                'payment_status' => [
                    'total_fee' => $enrollment->total_fee,
                    'paid_amount' => $enrollment->paid_amount,
                    'remaining_amount' => $enrollment->remaining_fee,
                    'payment_progress' => $enrollment->payment_progress_percentage,
                ],
            ];
        }

        return $report;
    }

    /** Notify the student, the batch teacher and Admins of a new enrollment. */
    public function notifyEnrollment(Enrollment $enrollment): void
    {
        $notifier = app(\App\Services\NotificationService::class);
        $enrollment->loadMissing('batch.course', 'batch.teacher', 'student');
        $batch = $enrollment->batch;
        $course = $batch?->course;
        $courseName = $course ? trim($course->name.' '.($course->level ?? '')) : 'a level';
        $batchName = $batch->name ?? '';

        $notifier->toUser($enrollment->student_id, [
            'type' => 'enrollment', 'icon' => 'fa-user-graduate', 'level' => 'success',
            'title' => 'Enrollment confirmed',
            'body' => "You are enrolled in {$courseName} ({$batchName}).",
            'url' => route('students.show', $enrollment->student_id),
        ]);

        if ($batch?->teacher_id) {
            $notifier->toUser($batch->teacher_id, [
                'type' => 'enrollment', 'icon' => 'fa-user-plus', 'level' => 'info',
                'title' => 'New student in your batch',
                'body' => ($enrollment->student->name ?? 'A student')." joined {$batchName}.",
                'url' => route('students.show', $enrollment->student_id),
            ]);
        }

        $notifier->toAdmins([
            'type' => 'enrollment', 'icon' => 'fa-user-graduate', 'level' => 'info',
            'title' => 'New enrollment',
            'body' => ($enrollment->student->name ?? 'A student')." enrolled in {$courseName} ({$batchName}).",
            'url' => route('students.show', ['student' => $enrollment->student_id, 'admission' => $enrollment->id]),
        ], auth()->id());
    }
}
