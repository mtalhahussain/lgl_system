<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Enrollment extends Model
{
    use \App\Models\Concerns\BelongsToBranch;

    protected function inheritedBranchId(): ?int
    {
        if ($this->batch_id) {
            return self::branchOf(Batch::class, $this->batch_id);
        }

        return $this->student_id ? self::branchOf(User::class, $this->student_id) : null;
    }

    /** A student studies only in the branch they are registered in; cross-branch transfer is not allowed (owner decision). */
    protected static function booted(): void
    {
        $refuse = fn () => throw \Illuminate\Validation\ValidationException::withMessages(['batch_id' => 'This batch belongs to another branch. A student studies only in their own branch; transfers between branches are not allowed.']);
        static::creating(function (Enrollment $enrollment) use ($refuse) {
            $studentBranch = self::branchOf(User::class, $enrollment->student_id);
            if ($studentBranch && (int) $studentBranch !== (int) $enrollment->branch_id) {
                $refuse();
            }
        });
        static::updating(function (Enrollment $enrollment) use ($refuse) {
            if ($enrollment->isDirty('batch_id') && $enrollment->batch_id
                && (int) self::branchOf(Batch::class, $enrollment->batch_id) !== (int) $enrollment->branch_id) {
                $refuse();
            }
        });
    }

    use HasFactory;

    protected $fillable = [
        'batch_id',
        'course_id',
        'student_id',
        'enrollment_date',
        'status',
        'total_fee',
        'paid_amount',
        'refunded_amount',
        'discount_amount',
        'notes',
        'transferred_to_batch_id',
        'transfer_date',
        'dropout_date',
        'dropout_reason',
        'transferred_from_enrollment_id',
        'enrollment_package_id',
        'level_plan_id',
    ];

    protected function casts(): array
    {
        return [
            'enrollment_date' => 'date',
            'transfer_date' => 'date',
            'dropout_date' => 'date',
            'total_fee' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
        ];
    }

    // Relationships
    public function packagePurchase()
    {
        return $this->belongsTo(EnrollmentPackage::class, 'enrollment_package_id');
    }

    public function levelPlan()
    {
        return $this->belongsTo(LevelPlan::class);
    }

    public function batch()
    {
        // Compatibility display for a real financial agreement awaiting a batch; never persisted as a batch.
        return $this->belongsTo(Batch::class)->withDefault(function (Batch $batch, Enrollment $enrollment) {
            if ($enrollment->batch_id === null && $enrollment->course_id) {
                $batch->name = 'Awaiting batch';
                $batch->course_id = $enrollment->course_id;
                $batch->setRelation('course', Course::find($enrollment->course_id));
            }
        });
    }

    public function student()
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function transferredToBatch()
    {
        return $this->belongsTo(Batch::class, 'transferred_to_batch_id');
    }

    public function feeInstallments()
    {
        return $this->hasMany(FeeInstallment::class);
    }

    /** Level fee payments only; charge payments are kept apart. */
    public function payments()
    {
        return $this->hasMany(Payment::class)->whereNull('enrollment_charge_id');
    }

    public function chargePayments()
    {
        return $this->hasMany(Payment::class)->whereNotNull('enrollment_charge_id');
    }

    public function charges()
    {
        return $this->hasMany(EnrollmentCharge::class);
    }

    public function chargesDueMinor(): int
    {
        return $this->charges->sum(fn ($charge) => $charge->dueMinor());
    }

    /** Level fee refunds only; charge refunds belong to their charge. */
    public function refunds()
    {
        return $this->hasMany(FeeRefund::class)->whereNull('enrollment_charge_id');
    }

    // Scopes
    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopeCompleted($query)
    {
        return $query->where('status', 'completed');
    }

    public function scopeDropped($query)
    {
        return $query->where('status', 'dropped');
    }

    public function payableMinor(): int
    {
        return \App\Support\Money::minor($this->total_fee) - \App\Support\Money::minor($this->discount_amount);
    }

    public function getRemainingFeeAttribute()
    {
        if ($this->status === 'transferred') {
            return '0.00';
        }
        return \App\Support\Money::decimal(max(0, $this->payableMinor() - \App\Support\Money::minor($this->net_paid)));
    }

    // Payments kept by the institute: posted payments less refunds.
    public function getNetPaidAttribute(): string
    {
        return \App\Support\Money::decimal(max(0, \App\Support\Money::minor($this->paid_amount) - \App\Support\Money::minor($this->refunded_amount ?? '0')));
    }

    // Derived from the stored amount (only the amount is kept); e.g. "10" or "12.5".
    public function getDiscountPercentageAttribute(): string
    {
        $gross = \App\Support\Money::minor($this->total_fee);
        if ($gross === 0) {
            return '0';
        }
        $basisPoints = intdiv(\App\Support\Money::minor($this->discount_amount) * 10000 + intdiv($gross, 2), $gross);

        return rtrim(rtrim(intdiv($basisPoints, 100).'.'.str_pad((string) ($basisPoints % 100), 2, '0', STR_PAD_LEFT), '0'), '.');
    }

    public function getPaymentProgressPercentageAttribute()
    {
        $net = $this->payableMinor();
        return $net > 0 ? (\App\Support\Money::minor($this->net_paid) / $net) * 100 : 100;
    }

    public function isFullyPaid()
    {
        return $this->remaining_fee <= 0;
    }

    public function hasOverdueInstallments()
    {
        return $this->feeInstallments()
            ->where('status', 'pending')
            ->where('due_date', '<', now())
            ->exists();
    }
}
