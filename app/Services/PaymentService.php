<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Enrollment;
use App\Models\EnrollmentCharge;
use App\Models\FeeRefund;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentReversal;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    public const REFUND_METHODS = ['cash' => 'Cash', 'bank' => 'Bank', 'jazzcash' => 'JazzCash', 'easypaisa' => 'Easypaisa'];

    public function pay(int $enrollmentId, string $amount, string $method, string $key, User $actor, ?string $reference = null, ?int $installmentId = null): Payment
    {
        abort_unless($actor->actsAsAdmin() && $actor->is_active, 403);
        $minor = Money::minor($amount);
        if ($minor <= 0 || ! in_array($method, ['cash', 'bank', 'card', 'jazzcash', 'easypaisa', 'online'], true)
            || ! preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $key)) {
            throw ValidationException::withMessages(['amount' => 'A positive amount, supported method and valid submission key are required.']);
        }
        $payload = hash('sha256', json_encode([$enrollmentId, $minor, $method, $reference, $installmentId, $actor->id]));

        try {
            return DB::transaction(function () use ($enrollmentId, $minor, $method, $key, $actor, $reference, $installmentId, $payload) {
                $enrollment = Enrollment::lockForUpdate()->findOrFail($enrollmentId);
                if ($enrollment->status === 'transferred') {
                    throw ValidationException::withMessages(['enrollment' => 'Record payments against the transferred enrollment.']);
                }
                $existing = Payment::where('submission_key', $key)->first();
                if ($existing) {
                    if (! hash_equals($existing->payload_hash, $payload)) {
                        throw ValidationException::withMessages(['submission_key' => 'Submission key was already used for different payment details.']);
                    }

                    return $existing;
                }
                $this->assertReconciled($enrollment);
                $installments = $enrollment->feeInstallments()->orderBy('due_date')->orderBy('id')->lockForUpdate()->get();
                if ($installmentId !== null) {
                    $installments = $installments->where('id', $installmentId);
                }
                $available = $installments->sum(fn ($row) => Money::minor($row->outstanding_amount));
                if ($minor > $available) {
                    throw ValidationException::withMessages(['amount' => 'Payment exceeds the outstanding scheduled amount.']);
                }
                // Capture the post-payment schedule before creating the immutable receipt.
                $remainingToAllocate = $minor;
                $balance = 0;
                $pending = [];
                foreach ($enrollment->feeInstallments()->orderBy('due_date')->orderBy('id')->lockForUpdate()->get() as $row) {
                    $outstanding = Money::minor($row->outstanding_amount);
                    if ($installmentId === null || $row->id === $installmentId) {
                        $allocated = min($remainingToAllocate, $outstanding);
                        $outstanding -= $allocated;
                        $remainingToAllocate -= $allocated;
                    }
                    if ($outstanding > 0) {
                        $balance += $outstanding;
                        $pending[] = ['due_date' => $row->due_date->toDateString(),
                            'amount' => Money::decimal($outstanding),
                            'status' => $row->due_date->lt(today()) ? 'Overdue' : ($row->due_date->isToday() ? 'Due today' : 'Upcoming')];
                    }
                }
                $payment = Payment::create(['enrollment_id' => $enrollment->id, 'amount' => Money::decimal($minor),
                    'method' => $method, 'reference' => $reference, 'paid_at' => now(), 'received_by' => $actor->id,
                    'receipt_number' => 'LGL-'.Str::ulid(), 'submission_key' => $key, 'payload_hash' => $payload, 'created_at' => now(),
                    'receipt_details' => ['student_name' => $enrollment->student->name, 'student_reference' => $enrollment->student->student_id,
                        'batch_name' => $enrollment->batch->name, 'course_name' => $enrollment->batch->course->name,
                        'course_level' => $enrollment->batch->course->level,
                        'remaining_dues' => ['balance' => Money::decimal($balance), 'installments' => $pending],
                        'fee_summary' => ['total_fee' => $enrollment->total_fee,
                            'discount' => $enrollment->discount_amount,
                            'payable' => Money::decimal($enrollment->payableMinor()),
                            'paid' => Money::decimal(Money::minor($enrollment->net_paid) + $minor),
                            'outstanding' => Money::decimal($balance)],
                        'institute_name' => institute_name(), 'currency_code' => \App\Models\Setting::get('currency_code', 'PKR'),
                        'timezone' => config('app.timezone')]]);
                $remaining = $minor;
                foreach ($installments as $installment) {
                    if ($remaining === 0) {
                        break;
                    }
                    $allocated = min($remaining, Money::minor($installment->outstanding_amount));
                    if ($allocated === 0) {
                        continue;
                    }
                    PaymentAllocation::create(['payment_id' => $payment->id, 'fee_installment_id' => $installment->id, 'amount' => Money::decimal($allocated)]);
                    $remaining -= $allocated;
                }
                $this->refreshBalances($enrollment);
                AuditLog::create(['actor_id' => $actor->id, 'action' => 'payment.posted', 'subject_type' => 'payment',
                    'subject_id' => $payment->id, 'changes' => ['amount' => $payment->amount, 'receipt_number' => $payment->receipt_number]]);

                return $payment;
            }, 3);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $exception) {
            $existing = Payment::where('submission_key', $key)->first();
            if (! $existing) {
                throw $exception;
            }
            if (! hash_equals($existing->payload_hash, $payload)) {
                throw ValidationException::withMessages(['submission_key' => 'Submission key was already used for different payment details.']);
            }

            return $existing;
        }
    }

    /** Collects an admission fee or transfer charge on its own receipt, outside the level installments. */
    public function payCharge(int $chargeId, string $amount, string $method, string $key, User $actor, ?string $reference = null): Payment
    {
        abort_unless($actor->actsAsAdmin() && $actor->is_active, 403);
        $minor = Money::minor($amount);
        if ($minor <= 0 || ! in_array($method, ['cash', 'bank', 'card', 'jazzcash', 'easypaisa', 'online'], true)
            || ! preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $key)) {
            throw ValidationException::withMessages(['amount' => 'A positive amount, supported method and valid submission key are required.']);
        }
        $payload = hash('sha256', json_encode(['charge', $chargeId, $minor, $method, $reference, $actor->id]));
        $replay = function () use ($key, $payload) {
            $existing = Payment::where('submission_key', $key)->first();
            if ($existing && ! hash_equals($existing->payload_hash, $payload)) {
                throw ValidationException::withMessages(['submission_key' => 'Submission key was already used for different payment details.']);
            }

            return $existing;
        };

        try {
            return DB::transaction(function () use ($chargeId, $minor, $method, $key, $actor, $reference, $payload, $replay) {
                $charge = EnrollmentCharge::findOrFail($chargeId);
                $enrollment = Enrollment::with(['student', 'batch.course'])->lockForUpdate()->findOrFail($charge->enrollment_id);
                if ($existing = $replay()) {
                    return $existing;
                }
                if ($enrollment->status === 'transferred') {
                    throw ValidationException::withMessages(['amount' => 'Collect charges on the enrollment it was transferred to.']);
                }
                $due = $charge->dueMinor();
                if ($minor > $due) {
                    throw ValidationException::withMessages(['amount' => 'Payment exceeds the outstanding '.strtolower($charge->label).'.']);
                }
                $payment = Payment::create(['enrollment_id' => $enrollment->id, 'enrollment_charge_id' => $charge->id, 'amount' => Money::decimal($minor),
                    'method' => $method, 'reference' => $reference, 'paid_at' => now(), 'received_by' => $actor->id,
                    'receipt_number' => 'LGL-'.Str::ulid(), 'submission_key' => $key, 'payload_hash' => $payload, 'created_at' => now(),
                    'receipt_details' => ['student_name' => $enrollment->student->name, 'student_reference' => $enrollment->student->student_id,
                        'batch_name' => $enrollment->batch->name, 'course_name' => $enrollment->batch->course->name,
                        'course_level' => $enrollment->batch->course->level,
                        'charge' => ['type' => $charge->type, 'label' => $charge->label, 'amount' => $charge->amount,
                            'paid' => Money::decimal($charge->keptMinor() + $minor), 'outstanding' => Money::decimal($due - $minor)],
                        'institute_name' => institute_name(), 'currency_code' => \App\Models\Setting::get('currency_code', 'PKR'),
                        'timezone' => config('app.timezone')]]);
                AuditLog::create(['actor_id' => $actor->id, 'action' => 'payment.posted', 'subject_type' => 'payment',
                    'subject_id' => $payment->id, 'changes' => ['amount' => $payment->amount, 'receipt_number' => $payment->receipt_number,
                        'charge_id' => $charge->id, 'charge_type' => $charge->type]]);

                return $payment;
            }, 3);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $exception) {
            return $replay() ?? throw $exception;
        }
    }

    /** Add a concession or correct the total extra discount on the agreed charge. */
    public function adjustDiscount(EnrollmentCharge $charge, string $discount, string $reason, User $actor,
        int $revision, int $expectedPaid, bool $correction): EnrollmentCharge
    {
        abort_unless($actor->is_active && $actor->actsAsAdmin() && (! $correction || $actor->isAdmin()), 403);
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['charge_reason' => 'Provide a reason of 5–500 characters.']);
        }
        $minor = Money::minor($discount);

        return DB::transaction(function () use ($charge, $minor, $reason, $actor, $revision, $expectedPaid, $correction) {
            $enrollment = Enrollment::lockForUpdate()->findOrFail($charge->enrollment_id);
            $charge = EnrollmentCharge::with(['payments.reversal', 'refunds'])->lockForUpdate()->findOrFail($charge->id);
            $last = $charge->latestAdjustment();
            $paid = $charge->keptMinor();
            $before = $charge->payableMinor();
            $totalDiscount = $correction ? $minor : $minor + Money::minor($charge->reduced_amount ?? '0');
            $after = Money::minor($charge->amount) - $totalDiscount;
            // Each revision can be consumed only once under the charge lock.
            if (($last?->id ?? 0) !== $revision || $expectedPaid !== $paid || $enrollment->status === 'transferred'
                || ($charge->type === 'plan' && $enrollment->levelPlan?->status === 'cancelled')) {
                throw ValidationException::withMessages(['charge_discount' => 'This charge has changed or is closed. Refresh and check the balance.']);
            }
            if ($minor < 0 || $after < max(0, $paid) || ($correction ? $after <= $before : $after >= $before)) {
                throw ValidationException::withMessages(['charge_discount' => 'Check the discount amount and the balance already paid.']);
            }
            if ($correction && (! $last || $last->changes['after_payable'] !== Money::decimal($before))) {
                throw ValidationException::withMessages(['charge_discount' => 'Only a recorded discount can be corrected.']);
            }
            $charge->update(['reduced_amount' => Money::decimal($totalDiscount)]);
            AuditLog::create(['actor_id' => $actor->id, 'action' => $correction ? 'charge.discount_corrected' : 'charge.reduced',
                'subject_type' => 'enrollment_charge', 'subject_id' => $charge->id, 'reason' => $reason,
                'changes' => ['type' => $charge->type, 'enrollment_id' => $charge->enrollment_id,
                    'submission_key' => "charge-{$charge->id}-revision-{$revision}", 'previous_adjustment_id' => $last?->id,
                    'before_payable' => Money::decimal($before), 'after_payable' => Money::decimal($after),
                    'paid' => Money::decimal($paid), 'remaining' => Money::decimal($after - $paid)]]);

            return $charge;
        }, 3);
    }

    public function reverse(Payment $payment, User $actor, string $reason): PaymentReversal
    {
        abort_unless($actor->actsAsAdmin() && $actor->is_active, 403);
        $package = $payment->enrollment->packagePurchase;
        if (! $package || ! in_array($payment->id, array_column($package->receipt_details['modules'], 'payment_id'), true)) {
            return $this->reverseSingle($payment, $actor, $reason);
        }

        // A single tender must never leave only one module reversed.
        return DB::transaction(function () use ($package, $payment, $actor, $reason) {
            $package = \App\Models\EnrollmentPackage::lockForUpdate()->findOrFail($package->id);
            $package->enrollments()->orderBy('id')->lockForUpdate()->get();
            $payments = $package->payments()->orderBy('enrollment_id')->get();
            if ($payments->count() !== count(array_filter(array_column($package->receipt_details['modules'], 'payment_id')))) {
                throw ValidationException::withMessages(['payment' => 'Package payment records require reconciliation.']);
            }
            foreach ($payments as $part) {
                $this->reverseSingle($part, $actor, $reason);
            }

            return $payment->reversal()->firstOrFail();
        }, 3);
    }

    private function reverseSingle(Payment $payment, User $actor, string $reason): PaymentReversal
    {
        abort_unless($actor->actsAsAdmin() && $actor->is_active, 403);
        if (strlen(trim($reason)) < 5 || strlen($reason) > 1000 || $payment->legacy_source !== null) {
            throw ValidationException::withMessages(['reason' => 'Provide a reason of 5–1000 characters. Imported opening balances need separate reconciliation.']);
        }

        return DB::transaction(function () use ($payment, $actor, $reason) {
            $enrollment = Enrollment::lockForUpdate()->findOrFail($payment->enrollment_id);
            if (PaymentReversal::where('payment_id', $payment->id)->exists()) {
                throw ValidationException::withMessages(['payment' => 'Payment was already reversed.']);
            }
            if (! $payment->enrollment_charge_id && $enrollment->refunds()->exists()) {
                throw ValidationException::withMessages(['payment' => 'This enrollment has a refund, so its payments cannot be reversed.']);
            }
            if ($payment->enrollment_charge_id && \App\Models\FeeRefund::where('enrollment_charge_id', $payment->enrollment_charge_id)->exists()) {
                throw ValidationException::withMessages(['payment' => 'This charge has a refund, so its payments cannot be reversed.']);
            }
            $this->assertReconciled($enrollment);
            $reversal = PaymentReversal::create(['payment_id' => $payment->id, 'reversed_by' => $actor->id, 'reason' => trim($reason), 'created_at' => now()]);
            $this->refreshBalances($enrollment);
            AuditLog::create(['actor_id' => $actor->id, 'action' => 'payment.reversed', 'subject_type' => 'payment',
                'subject_id' => $payment->id, 'reason' => trim($reason), 'changes' => ['reversal_id' => $reversal->id]]);

            return $reversal;
        }, 3);
    }

    /**
     * Changes the discount and moves the difference through the unpaid part of the schedule only:
     * more discount trims the latest installments' outstanding amounts; less discount is added to
     * the latest unpaid installment (or the last one). Paid amounts never change.
     */
    public function changeDiscount(Enrollment $enrollment, string $percentage, User $actor, string $reason, ?array $refund = null, ?int $fixedDiscountMinor = null): Enrollment
    {
        // Refunds stay Admin-only: Staff may change a discount only when no refund is recorded with it.
        abort_unless(($actor->isAdmin() || ($actor->isStaff() && $refund === null)) && $actor->is_active, 403);
        if (strlen(trim($reason)) < 5 || strlen($reason) > 1000) {
            throw ValidationException::withMessages(['reason' => 'Provide a reason of 5–1000 characters.']);
        }
        $basisPoints = Money::minor($percentage);
        $discountField = $fixedDiscountMinor === null ? 'discount_percentage' : 'discount_amount';
        if ($basisPoints > 10000) {
            throw ValidationException::withMessages(['discount_percentage' => 'Discount cannot exceed 100%.']);
        }

        $details = [$enrollment->id, $basisPoints, trim($reason), $refund['method'] ?? null, $refund['reference'] ?? null, $actor->id];
        if ($fixedDiscountMinor !== null) {
            $details[] = $fixedDiscountMinor;
        }
        $payload = hash('sha256', json_encode($details));

        return DB::transaction(function () use ($enrollment, $basisPoints, $actor, $reason, $refund, $payload, $fixedDiscountMinor, $discountField) {
            $enrollment = Enrollment::lockForUpdate()->findOrFail($enrollment->id);
            if ($enrollment->enrollment_package_id !== null || $enrollment->level_plan_id !== null) {
                throw ValidationException::withMessages([$discountField => 'Package and multi-level plan prices are fixed by the combined agreement and cannot be edited separately.']);
            }
            // A repeated submission of the same refund returns the already-applied result.
            if (! empty($refund['submission_key']) && ($existing = FeeRefund::where('submission_key', $refund['submission_key'])->first())) {
                if (! hash_equals($existing->payload_hash, $payload) || (int) $existing->enrollment_id !== (int) $enrollment->id) {
                    throw ValidationException::withMessages(['submission_key' => 'Submission key was already used for different refund details.']);
                }

                return $enrollment;
            }
            if ($enrollment->status === 'transferred') {
                throw ValidationException::withMessages([$discountField => 'Change the discount on the enrollment it was transferred to.']);
            }
            $this->assertReconciled($enrollment);
            $gross = Money::minor($enrollment->total_fee);
            $oldDiscount = Money::minor($enrollment->discount_amount);
            $newDiscount = $fixedDiscountMinor ?? intdiv($gross * $basisPoints + 5000, 10000);
            if ($newDiscount < 0 || $newDiscount > $gross) {
                throw ValidationException::withMessages([$discountField => 'Discount amount cannot exceed the original fee.']);
            }
            if ($newDiscount === $oldDiscount) {
                throw ValidationException::withMessages([$discountField => 'The discount is unchanged.']);
            }
            // Level payments only: admission and transfer charges are never refunded by a discount.
            $levelKept = Money::minor($enrollment->paid_amount) - Money::minor($enrollment->refunded_amount ?? '0');
            $refundMinor = max(0, $levelKept - ($gross - $newDiscount));
            if ($refundMinor > 0 && empty($refund['method'])) {
                // Highest % whose rounded discount still leaves the net at or above what the student has paid.
                $maxBasisPoints = intdiv(($gross - $levelKept) * 10000, max(1, $gross));
                while ($maxBasisPoints > 0 && intdiv($gross * $maxBasisPoints + 5000, 10000) > $gross - $levelKept) {
                    $maxBasisPoints--;
                }
                $max = rtrim(rtrim(intdiv($maxBasisPoints, 100).'.'.str_pad((string) ($maxBasisPoints % 100), 2, '0', STR_PAD_LEFT), '0'), '.');
                throw ValidationException::withMessages(['refund_method' => 'This student has already paid '.currency_format(Money::decimal($levelKept))
                    .'. This discount needs a refund of '.currency_format(Money::decimal($refundMinor)).': choose how it was refunded, or keep the discount at '
                    .($fixedDiscountMinor === null ? $max.'%' : currency_format(Money::decimal(max(0, $gross - $levelKept)))).' or less.']);
            }
            if ($refundMinor > 0 && (! array_key_exists($refund['method'], self::REFUND_METHODS)
                || ! preg_match('/^[A-Za-z0-9_-]{16,64}$/D', (string) ($refund['submission_key'] ?? '')))) {
                throw ValidationException::withMessages(['refund_method' => 'Choose a supported refund method.']);
            }
            $installments = $enrollment->feeInstallments()->orderByDesc('due_date')->orderByDesc('id')->lockForUpdate()->get();
            $changes = [];
            $adjust = function ($installment, int $delta) use (&$changes) {
                $before = $installment->amount;
                $installment->update(['amount' => Money::decimal(Money::minor($installment->amount) + $delta)]);
                $changes[] = ['installment_id' => $installment->id, 'before' => $before, 'after' => $installment->amount];
            };
            if ($newDiscount > $oldDiscount) {
                $remaining = $newDiscount - $oldDiscount;
                foreach ($installments as $installment) {
                    $cut = min($remaining, Money::minor($installment->outstanding_amount));
                    if ($cut > 0) {
                        $adjust($installment, -$cut);
                        $remaining -= $cut;
                    }
                    if ($remaining === 0) {
                        break;
                    }
                }
                // Whatever the unpaid schedule could not absorb is the refund; paid installments stay as they are.
                if ($remaining !== $refundMinor) {
                    throw ValidationException::withMessages(['enrollment' => 'This enrollment needs balance reconciliation before changing the discount.']);
                }
            } else {
                $target = $installments->first(fn ($row) => Money::minor($row->outstanding_amount) > 0) ?? $installments->first();
                if (! $target) {
                    throw ValidationException::withMessages([$discountField => 'Create a fee schedule before changing the discount.']);
                }
                $adjust($target, $oldDiscount - $newDiscount);
            }
            $before = $enrollment->discount_amount;
            $enrollment->update(['discount_amount' => Money::decimal($newDiscount)]);
            $feeRefund = null;
            if ($refundMinor > 0) {
                $enrollment->loadMissing(['student', 'batch.course']);
                $feeRefund = FeeRefund::create(['enrollment_id' => $enrollment->id, 'amount' => Money::decimal($refundMinor),
                    'method' => $refund['method'], 'reference' => $refund['reference'] ?? null, 'reason' => trim($reason),
                    'refunded_at' => now(), 'refunded_by' => $actor->id, 'voucher_number' => 'RFD-'.Str::ulid(),
                    'submission_key' => $refund['submission_key'], 'payload_hash' => $payload, 'created_at' => now(),
                    'slip_details' => ['student_name' => $enrollment->student->name, 'student_reference' => $enrollment->student->student_id,
                        'batch_name' => $enrollment->batch->name, 'course_name' => $enrollment->batch->course->name,
                        'discount_percentage' => $enrollment->discount_percentage, 'institute_name' => institute_name(),
                        'currency_code' => \App\Models\Setting::get('currency_code', 'PKR'), 'timezone' => config('app.timezone')]]);
                $enrollment->update(['refunded_amount' => Money::decimal(Money::minor($enrollment->refunded_amount ?? '0') + $refundMinor)]);
            }
            $this->refreshBalances($enrollment);
            $this->assertReconciled($enrollment);
            AuditLog::create(['actor_id' => $actor->id, 'action' => 'enrollment.discount_changed', 'subject_type' => 'enrollment',
                'subject_id' => $enrollment->id, 'reason' => trim($reason),
                'changes' => ['before' => ['discount_amount' => $before], 'after' => ['discount_amount' => $enrollment->discount_amount,
                    'discount_percentage' => $enrollment->discount_percentage], 'installments' => $changes,
                    'refund' => $feeRefund ? ['id' => $feeRefund->id, 'amount' => $feeRefund->amount, 'voucher_number' => $feeRefund->voucher_number] : null]]);

            return $enrollment;
        }, 3);
    }

    public function assertReconciled(Enrollment $enrollment): void
    {
        $payments = $enrollment->payments()->posted()->with('allocations')->get();
        $paid = $payments->sum(fn ($payment) => Money::minor($payment->amount));
        $invalidPayment = $payments->contains(fn ($payment) => $payment->allocations->sum(fn ($row) => Money::minor($row->amount)) !== Money::minor($payment->amount));
        $scheduled = $enrollment->feeInstallments()->pluck('amount')->sum(fn ($value) => Money::minor($value));
        $net = $enrollment->payableMinor();
        // Refunds leave paid installments intact, so the schedule covers the net fee plus refunded amounts.
        $refunded = $enrollment->refunds()->pluck('amount')->sum(fn ($value) => Money::minor($value));
        $allocated = 0;
        $invalidAllocation = false;
        foreach ($enrollment->feeInstallments()->get() as $installment) {
            $rowPaid = $installment->allocations()->whereHas('payment', fn ($query) => $query->posted())->get();
            $total = $rowPaid->sum(fn ($row) => Money::minor($row->amount));
            $allocated += $total;
            if ($total > Money::minor($installment->amount)
                || $rowPaid->contains(fn ($row) => $row->payment->enrollment_id !== $enrollment->id)) {
                $invalidAllocation = true;
            }
        }
        if ($paid !== Money::minor($enrollment->paid_amount) || $refunded !== Money::minor($enrollment->refunded_amount ?? '0')
            || $scheduled !== $net + $refunded || $paid > $net + $refunded || $allocated !== $paid || $invalidAllocation || $invalidPayment) {
            throw ValidationException::withMessages(['enrollment' => 'This enrollment needs balance reconciliation before collecting payments.']);
        }
    }

    private function refreshBalances(Enrollment $enrollment): void
    {
        $paid = $enrollment->payments()->posted()->pluck('amount')->sum(fn ($value) => Money::minor($value));
        $enrollment->update(['paid_amount' => Money::decimal($paid)]);
        foreach ($enrollment->feeInstallments()->get() as $installment) {
            $outstanding = Money::minor($installment->outstanding_amount);
            $installment->update(['status' => $outstanding === 0 ? 'paid' : 'pending',
                'paid_date' => $outstanding === 0 ? ($installment->paid_date ?? today()) : null]);
        }
    }
}
