<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\TeacherDue;
use App\Models\TeacherPayout;
use App\Models\TeacherPayoutReversal;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PayrollService
{
    public const METHODS = ['cash' => 'Cash', 'bank' => 'Bank', 'cheque' => 'Cheque', 'jazzcash' => 'JazzCash', 'easypaisa' => 'Easypaisa'];

    /** Creates one salary due per active fixed-salary teacher for the month; existing dues are skipped. */
    public function generateSalaries(string $period, User $actor): array
    {
        $this->assertAdmin($actor);
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $period) || $period > now()->format('Y-m')) {
            throw ValidationException::withMessages(['period' => 'Choose the current or a past month.']);
        }
        $created = 0;
        $skipped = 0;
        $teachers = User::whereIn('role', User::PAID_ROLES)->where('is_active', true)->where('salary_type', 'monthly')
            ->where('monthly_salary', '>', 0)
            // A monthly salary belongs to the home branch: a branch run pays only its home teachers and staff.
            ->when(app(\App\Support\BranchContext::class)->scopeId(), fn ($query, $branchId) => $query->where('branch_id', $branchId))
            ->orderBy('id')->get(['id', 'name', 'monthly_salary']);
        foreach ($teachers as $teacher) {
            $key = "salary:{$teacher->id}:{$period}";
            if (TeacherDue::where('active_key', $key)->exists()) {
                $skipped++;

                continue;
            }
            $amount = Money::decimal(Money::minor((string) $teacher->monthly_salary));
            try {
                DB::transaction(function () use ($teacher, $period, $key, $amount, $actor) {
                    $due = TeacherDue::create(['teacher_id' => $teacher->id, 'kind' => 'salary', 'period' => $period,
                        'rate' => $amount, 'amount' => $amount, 'active_key' => $key, 'created_by' => $actor->id, 'created_at' => now()]);
                    $this->audit($actor, 'teacher_due.created', $due, ['amount' => $amount, 'period' => $period]);
                }, 3);
                $created++;
            } catch (UniqueConstraintViolationException) {
                $skipped++;
            }
        }

        return ['created' => $created, 'skipped' => $skipped];
    }

    /** Month run: fixed monthly salaries only. Per-student teachers are paid per completed batch (generateBatchDue). */
    public function generateMonth(string $period, User $actor): array
    {
        return ['salaries' => $this->generateSalaries($period, $actor)];
    }

    public function generateBatchDue(int $batchId, User $actor): TeacherDue
    {
        $this->assertAdmin($actor);
        try {
            return DB::transaction(function () use ($batchId, $actor) {
                $batch = Batch::lockForUpdate()->findOrFail($batchId);
                if ($batch->status !== 'completed') {
                    throw ValidationException::withMessages(['batch_id' => 'Only completed batches can be paid.']);
                }
                if (TeacherDue::open()->where('batch_id', $batchId)->where('kind', 'batch')->lockForUpdate()->first()) {
                    throw ValidationException::withMessages(['batch_id' => 'This batch already has earnings. Review existing dues before generating again.']);
                }
                $calculator = app(BatchPayrollCalculator::class);
                $rows = $calculator->inputs($batch);
                $shares = $calculator->calculate($rows);
                if (! $shares) {
                    throw ValidationException::withMessages(['batch_id' => 'No eligible per-student earnings for this batch.']);
                }
                $first = null;
                foreach ($shares as $id => $share) {
                    $due = TeacherDue::create(['teacher_id' => $id, 'kind' => 'batch', 'period' => null, 'batch_id' => $batchId,
                        'student_count' => count($share['lines']), 'rate' => Money::decimal($share['rate']), 'amount' => Money::decimal($share['amount']),
                        'batch_calculation' => ['hash' => hash('sha256', json_encode($rows)), 'lines' => $share['lines'], 'teachers' => count($shares)],
                        'active_key' => 'batch:'.$batchId.(count($shares) > 1 ? ':teacher:'.$id : ''),
                        'created_by' => $actor->id, 'created_at' => now()]);
                    $this->audit($actor, 'teacher_due.created', $due, ['amount' => $due->amount, 'batch_id' => $batchId,
                        'teacher_id' => $id, 'students' => $due->student_count]);
                    $first ??= $due;
                }

                return $first;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['batch_id' => 'This batch already has earnings.']);
        }
    }

    private function batchDues(int $batchId)
    {
        return TeacherDue::open()->where('batch_id', $batchId)->where('kind', 'batch')
            ->whereNull('period')->orderBy('id')->lockForUpdate()->get();
    }

    private function changed(Batch $batch, TeacherDue $due): bool
    {
        $rows = app(BatchPayrollCalculator::class)->inputs($batch);

        return $batch->status !== 'completed' || ($due->batch_calculation
            ? $due->batch_calculation['hash'] !== hash('sha256', json_encode($rows))
            : count($rows) !== $due->student_count || collect($rows)->contains('withdrawn', true));
    }

    public function refreshBatchDue(int $batchId, User $actor): ?string
    {
        try {
            return DB::transaction(function () use ($batchId, $actor) {
                $batch = Batch::lockForUpdate()->findOrFail($batchId);
                $dues = $this->batchDues($batchId);
                if ($dues->isEmpty() || ! $this->changed($batch, $dues->first())) {
                    return null;
                }
                if (! $actor->isAdmin()) {
                    return 'Ask Admin to review payroll for this batch.';
                }
                if ($dues->contains(fn ($due) => $due->payouts()->posted()->exists())) {
                    return 'Teacher pay already posted. Reverse the payouts in Payroll before recalculating this batch.';
                }
                $this->void($dues->first(), $actor, 'Recalculated automatically after enrollment changed.');
                if (! app(BatchPayrollCalculator::class)->inputs($batch)) {
                    return 'No eligible student earnings remain. Unpaid batch dues were voided.';
                }
                $this->generateBatchDue($batchId, $actor);

                return null;
            }, 3);
        } catch (ValidationException $e) {
            return 'Review batch payroll. '.collect($e->errors())->flatten()->first();
        }
    }

    public function void(TeacherDue $due, User $actor, string $reason): TeacherDue
    {
        $this->assertAdmin($actor);
        $this->assertReason($reason);

        return DB::transaction(function () use ($due, $actor, $reason) {
            if ($due->kind === 'batch' && ! $due->period) {
                Batch::lockForUpdate()->findOrFail($due->batch_id);
                $group = $this->batchDues($due->batch_id);
            } else {
                $group = TeacherDue::open()->whereKey($due->id)->lockForUpdate()->get();
            }
            if (! $group->find($due->id)) {
                throw ValidationException::withMessages(['due' => 'This due was already voided.']);
            }
            foreach ($group as $item) {
                if ($item->payouts()->posted()->exists()) {
                    throw ValidationException::withMessages(['due' => 'Reverse all related payouts before voiding these earnings.']);
                }
                $item->update(['active_key' => null, 'voided_at' => now(), 'voided_by' => $actor->id, 'void_reason' => trim($reason)]);
                $this->audit($actor, 'teacher_due.voided', $item, [], trim($reason));
            }

            return $group->find($due->id);
        }, 3);
    }

    public function pay(int $dueId, string $amount, string $method, string $key, User $actor, ?string $reference = null): TeacherPayout
    {
        $this->assertAdmin($actor);
        $minor = Money::minor($amount);
        if ($minor <= 0 || ! array_key_exists($method, self::METHODS) || ! preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $key)) {
            throw ValidationException::withMessages(['amount' => 'A positive amount, supported method and valid submission key are required.']);
        }
        $payload = hash('sha256', json_encode([$dueId, $minor, $method, $reference, $actor->id]));

        try {
            return DB::transaction(function () use ($dueId, $minor, $method, $key, $actor, $reference, $payload) {
                $candidate = TeacherDue::findOrFail($dueId);
                $batch = $candidate->batch_calculation ? Batch::lockForUpdate()->findOrFail($candidate->batch_id) : null;
                $due = TeacherDue::lockForUpdate()->findOrFail($dueId);
                if ($existing = $this->existingPayout($key, $payload)) {
                    return $existing;
                }
                if ($due->voided_at) {
                    throw ValidationException::withMessages(['amount' => 'This due was voided.']);
                }
                if ($batch && $this->changed($batch, $due)) {
                    throw ValidationException::withMessages(['amount' => 'Class or student details changed. Reverse any payouts, then void and regenerate batch earnings.']);
                }
                $due->load(['payouts.reversal', 'teacher:id,name,employee_id', 'batch:id,name']);
                if ($minor > $due->outstandingMinor()) {
                    throw ValidationException::withMessages(['amount' => 'Payout exceeds the outstanding amount.']);
                }
                $payout = TeacherPayout::create(['teacher_due_id' => $due->id, 'amount' => Money::decimal($minor),
                    'method' => $method, 'reference' => $reference, 'paid_at' => now(), 'paid_by' => $actor->id,
                    'voucher_number' => \App\Models\Branch::receiptPrefix($due->branch_id).'PAY-'.Str::ulid(), 'submission_key' => $key, 'payload_hash' => $payload, 'created_at' => now(),
                    'slip_details' => ['branch' => \App\Models\Branch::receiptDetails($due->branch_id), 'teacher_name' => $due->teacher->name, 'teacher_reference' => $due->teacher->employee_id,
                        'description' => $due->label(), 'due_amount' => $due->amount,
                        'institute_name' => institute_name(), 'currency_code' => \App\Models\Setting::get('currency_code', 'PKR'),
                        'timezone' => config('app.timezone')]]);
                $this->audit($actor, 'teacher_payout.posted', $payout, ['amount' => $payout->amount, 'voucher_number' => $payout->voucher_number]);

                return $payout;
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            return $this->existingPayout($key, $payload) ?? throw $exception;
        }
    }

    public function reverse(TeacherPayout $payout, User $actor, string $reason): TeacherPayoutReversal
    {
        $this->assertAdmin($actor);
        $this->assertReason($reason);

        return DB::transaction(function () use ($payout, $actor, $reason) {
            TeacherDue::lockForUpdate()->findOrFail($payout->teacher_due_id);
            if (TeacherPayoutReversal::where('teacher_payout_id', $payout->id)->exists()) {
                throw ValidationException::withMessages(['payout' => 'Payout was already reversed.']);
            }
            $reversal = TeacherPayoutReversal::create(['teacher_payout_id' => $payout->id, 'reversed_by' => $actor->id,
                'reason' => trim($reason), 'created_at' => now()]);
            $this->audit($actor, 'teacher_payout.reversed', $payout, ['reversal_id' => $reversal->id], trim($reason));

            return $reversal;
        }, 3);
    }

    private function existingPayout(string $key, string $payload): ?TeacherPayout
    {
        $existing = TeacherPayout::where('submission_key', $key)->first();
        if ($existing && ! hash_equals($existing->payload_hash, $payload)) {
            throw ValidationException::withMessages(['submission_key' => 'Submission key was already used for different payout details.']);
        }

        return $existing;
    }

    private function assertAdmin(User $actor): void
    {
        abort_unless($actor->isAdmin() && $actor->is_active, 403);
    }

    private function assertReason(string $reason): void
    {
        if (strlen(trim($reason)) < 5 || strlen($reason) > 1000) {
            throw ValidationException::withMessages(['reason' => 'Provide a reason of 5–1000 characters.']);
        }
    }

    private function audit(User $actor, string $action, $subject, array $changes, ?string $reason = null): void
    {
        AuditLog::create(['actor_id' => $actor->id, 'action' => $action, 'subject_type' => $subject instanceof TeacherDue ? 'teacher_due' : 'teacher_payout',
            'subject_id' => $subject->id, 'reason' => $reason, 'changes' => $changes]);
    }
}
