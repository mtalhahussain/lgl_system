<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\Enrollment;
use App\Models\StudentCertificate;
use App\Models\StudentExamResult;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AdmissionEditService
{
    public function __construct(private PaymentService $payments) {}

    public function state(Enrollment $row): array
    {
        $row->loadMissing(['feeInstallments.allocations', 'batch', 'payments']);
        $dateEditable = ! $row->transferred_from_enrollment_id && $row->payments->isEmpty()
            && ! $row->refunds()->exists()
            && ! Attendance::where('student_id', $row->student_id)
                ->whereHas('classSession', fn ($q) => $q->where('batch_id', $row->batch_id))->exists()
            && ! StudentExamResult::where('student_id', $row->student_id)
                ->whereHas('batchExam', fn ($q) => $q->where('batch_id', $row->batch_id))->exists()
            && ! StudentCertificate::where('student_id', $row->student_id)
                ->where('level', $row->batch->course->level)->exists();

        $schedule = $row->feeInstallments->sortBy('id')->mapWithKeys(fn ($item) => [$item->id => [
            'amount' => $item->amount, 'due_date' => $item->due_date->toDateString(),
            'editable' => $item->allocations->isEmpty() && ! in_array($item->status, ['paid', 'cancelled'], true)
                && Money::minor($item->amount) > 0,
        ]])->all();
        $date = $row->enrollment_date->toDateString();
        $revision = AuditLog::where('subject_type', 'enrollment')->where('subject_id', $row->id)->max('id');
        $key = hash_hmac('sha256', json_encode([auth()->id(), $row->id, $row->batch_id, $date, $dateEditable, $schedule, $revision]), config('app.key'));

        return compact('date', 'dateEditable', 'schedule', 'key');
    }

    public function save(Enrollment $enrollment, array $data): void
    {
        DB::transaction(function () use ($enrollment, $data) {
            Batch::lockForUpdate()->findOrFail($enrollment->batch_id);
            $row = Enrollment::lockForUpdate()->findOrFail($enrollment->id);
            if ($row->status !== 'active' || $row->enrollment_package_id || $row->batch_id !== $enrollment->batch_id) {
                throw ValidationException::withMessages(['admission' => 'Only active individual admissions can be edited.']);
            }
            $row->setRelation('feeInstallments', $row->feeInstallments()->orderBy('id')->lockForUpdate()->get());
            if ($data['admission_date'] !== $row->enrollment_date->toDateString()) {
                // Attendance marking locks the session before checking the roster.
                $row->batch->classSessions()->lockForUpdate()->pluck('id');
            }
            $before = $this->state($row);
            if (! hash_equals($before['key'], $data['edit_key'])) {
                throw ValidationException::withMessages(['admission' => 'This admission changed. Reopen Edit Admission to review the latest values.']);
            }
            $this->payments->assertReconciled($row);
            $dateChanged = $data['admission_date'] !== $before['date'];
            if ($dateChanged && ! $before['dateEditable']) {
                throw ValidationException::withMessages(['admission_date' => 'Admission date is locked by payment, transfer or academic history.']);
            }
            $updates = $data['schedule'] ?? [];
            $editable = array_filter($before['schedule'], fn ($item) => $item['editable']);
            if (array_diff_key($updates, $editable) || array_diff_key($editable, $updates)) {
                throw ValidationException::withMessages(['schedule' => 'Edit only the listed unpaid installments.']);
            }
            $delta = 0;
            $changes = [];
            foreach ($updates as $id => $item) {
                $original = $editable[$id];
                $amount = Money::minor((string) $item['amount']);
                $delta += $amount - Money::minor($original['amount']);
                if (($dateChanged || $item['due_date'] !== $original['due_date']) && $item['due_date'] < $data['admission_date']) {
                    throw ValidationException::withMessages(['schedule' => 'Due dates must be on or after admission.']);
                }
                $values = ['amount' => Money::decimal($amount), 'due_date' => $item['due_date']];
                if (array_diff_assoc($values, $original)) {
                    $changes[$id] = $values;
                }
            }
            if ($delta !== 0 || (! $dateChanged && ! $changes)) {
                throw ValidationException::withMessages(['schedule' => $delta !== 0
                    ? 'Keep the same installment total. Use Edit discount to change the agreed fee.'
                    : 'Change the admission date or an unpaid installment before saving.']);
            }
            $fee = Money::minor($row->admission_fee);
            if ($fee > 0) {
                $first = $row->feeInstallments->sortBy([['due_date', 'asc'], ['id', 'asc']])->first();
                $plan = array_replace($before['schedule'], $changes);
                $firstDate = $plan[$first->id]['due_date'];
                foreach ($plan as $id => $item) {
                    if ([$item['due_date'], $id] < [$firstDate, $first->id] || Money::minor($plan[$first->id]['amount']) < $fee) {
                        throw ValidationException::withMessages(['schedule' => 'Keep the admission fee in the first installment and its date first.']);
                    }
                }
            }
            if ($dateChanged) {
                $row->update(['enrollment_date' => $data['admission_date']]);
            }
            foreach ($changes as $id => $values) {
                $row->feeInstallments->find($id)->update($values);
            }
            $this->payments->assertReconciled($row);
            AuditLog::create(['actor_id' => auth()->id(), 'action' => 'enrollment.edited', 'subject_type' => 'enrollment',
                'subject_id' => $row->id, 'reason' => $data['edit_reason'], 'changes' => [
                    'submission_key' => $before['key'], 'previous_date' => $before['date'], 'date' => $data['admission_date'],
                    'previous_installments' => array_intersect_key($editable, $changes), 'installments' => $changes,
                ]]);
        }, 3);
    }
}
