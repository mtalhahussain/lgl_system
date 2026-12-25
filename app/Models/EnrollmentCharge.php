<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;

/** A one-off charge collected separately from the level fee: the admission fee or a batch transfer charge. */
class EnrollmentCharge extends Model
{
    public const TYPES = ['admission' => 'Admission fee', 'transfer' => 'Transfer charge', 'plan' => 'Multi-level package'];

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'reduced_amount' => 'decimal:2', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        // Discounts, corrections and plan cancellations change only the reduction; the original amount never changes.
        static::updating(function (self $charge) {
            if (array_keys($charge->getDirty()) !== ['reduced_amount']) {
                throw new \LogicException('Charges are immutable.');
            }
        });
        static::deleting(fn () => throw new \LogicException('Charges cannot be deleted.'));
    }

    public function enrollment()
    {
        return $this->belongsTo(Enrollment::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function refunds()
    {
        return $this->hasMany(FeeRefund::class);
    }

    /** Agreed due dates; empty when the whole charge is due on the day it is added. */
    public function installments()
    {
        return $this->hasMany(ChargeInstallment::class)->orderBy('due_date')->orderBy('id');
    }

    public function latestAdjustment(): ?AuditLog
    {
        return AuditLog::where('subject_type', 'enrollment_charge')->where('subject_id', $this->id)
            ->whereIn('action', ['charge.reduced', 'charge.discount_corrected'])->latest('id')->first();
    }

    /** Agreed charge after cancellations and additional discounts. */
    public function payableMinor(): int
    {
        return Money::minor($this->amount) - Money::minor($this->reduced_amount ?? '0');
    }

    public function refundedMinor(): int
    {
        return $this->refunds->sum(fn ($refund) => Money::minor($refund->amount));
    }

    public function getLabelAttribute(): string
    {
        return self::TYPES[$this->type] ?? ucfirst($this->type);
    }

    public function paidMinor(): int
    {
        $payments = $this->relationLoaded('payments') ? $this->payments->filter(fn ($payment) => ! $payment->reversal)
            : $this->payments()->posted()->get();

        return $payments->sum(fn ($payment) => Money::minor($payment->amount));
    }

    /** Paid less refunded. */
    public function keptMinor(): int
    {
        return $this->paidMinor() - $this->refundedMinor();
    }

    public function dueMinor(): int
    {
        return max(0, $this->payableMinor() - $this->keptMinor());
    }

    /**
     * Installments with their payable and outstanding amounts in minor units. A reduction comes off the latest
     * installments; money kept settles the earliest first.
     */
    public function scheduleRows(): \Illuminate\Support\Collection
    {
        $payable = $this->payableMinor();
        $kept = $this->installments->isEmpty() ? 0 : max(0, $this->keptMinor());

        return $this->installments->map(function (ChargeInstallment $row) use (&$payable, &$kept) {
            $amount = min(Money::minor($row->amount), $payable);
            $paid = min($amount, $kept);
            $payable -= $amount;
            $kept -= $paid;

            return (object) ['id' => $row->id, 'due_date' => $row->due_date, 'payable' => $amount, 'outstanding' => $amount - $paid];
        })->toBase();
    }

    /** Earliest date with an unpaid amount; null when nothing is due. */
    public function nextDueDate(): ?\DateTimeInterface
    {
        if ($this->dueMinor() === 0) {
            return null;
        }

        return $this->installments->isEmpty() ? $this->created_at : $this->scheduleRows()->firstWhere('outstanding', '>', 0)?->due_date;
    }

    /** Unpaid amount whose due date is before today; an unscheduled charge is due on the day it is added. */
    public function overdueMinor(): int
    {
        return $this->unpaidDueBefore(today());
    }

    /** Unpaid amount due today or earlier. */
    public function dueNowMinor(): int
    {
        return $this->installments->isEmpty() ? $this->dueMinor() : $this->unpaidDueBefore(today()->addDay());
    }

    private function unpaidDueBefore(\DateTimeInterface $date): int
    {
        if ($this->installments->isEmpty()) {
            return $this->created_at?->lt($date) ? $this->dueMinor() : 0;
        }

        return $this->scheduleRows()->filter(fn ($row) => $row->due_date->lt($date))->sum('outstanding');
    }
}
