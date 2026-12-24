<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One agreed due date of a package charge. What is paid is derived from the charge, see EnrollmentCharge::scheduleRows(). */
class ChargeInstallment extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'due_date' => 'date', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Package installments are immutable.'));
        static::deleting(fn () => throw new \LogicException('Package installments cannot be deleted.'));
    }

    public function charge()
    {
        return $this->belongsTo(EnrollmentCharge::class, 'enrollment_charge_id');
    }
}
