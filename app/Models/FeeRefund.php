<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FeeRefund extends Model
{
    use \App\Models\Concerns\BelongsToBranch;

    protected function inheritedBranchId(): ?int
    {
        return $this->enrollment_id ? Enrollment::whereKey($this->enrollment_id)->value('branch_id') : null;
    }

    public $timestamps = false;

    protected $guarded = ['id', 'branch_id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'refunded_at' => 'datetime', 'created_at' => 'datetime', 'slip_details' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Refunds are immutable.'));
        static::deleting(fn () => throw new \LogicException('Refunds cannot be deleted.'));
    }

    public function charge()
    {
        return $this->belongsTo(EnrollmentCharge::class, 'enrollment_charge_id');
    }

    public function enrollment()
    {
        return $this->belongsTo(Enrollment::class);
    }
}
