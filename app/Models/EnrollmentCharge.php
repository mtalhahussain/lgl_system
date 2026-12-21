<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;

/** A one-off charge collected separately from the level fee: the admission fee or a batch transfer charge. */
class EnrollmentCharge extends Model
{
    use \App\Models\Concerns\BelongsToBranch;

    protected function inheritedBranchId(): ?int
    {
        return $this->enrollment_id ? Enrollment::whereKey($this->enrollment_id)->value('branch_id') : null;
    }

    public const TYPES = ['admission' => 'Admission fee', 'transfer' => 'Transfer charge', 'plan' => 'Multi-level package'];

    public $timestamps = false;

    protected $guarded = ['id', 'branch_id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'reduced_amount' => 'decimal:2', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        // Only a plan cancellation may reduce the payable part; the original amount never changes.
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

    /** Amount still owed for this charge after any cancellation reduction. */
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
}
