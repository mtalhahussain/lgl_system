<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EnrollmentPackage extends Model
{
    use \App\Models\Concerns\BelongsToBranch;

    protected function inheritedBranchId(): ?int
    {
        return $this->student_id ? User::whereKey($this->student_id)->value('branch_id') : null;
    }

    public $timestamps = false;

    protected $guarded = ['id', 'branch_id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'receipt_details' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Package receipts are immutable. Reverse the linked payments.'));
        static::deleting(fn () => throw new \LogicException('Package history cannot be deleted.'));
    }

    public function enrollments()
    {
        return $this->hasMany(Enrollment::class);
    }

    public function student()
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function payments()
    {
        return Payment::whereIn('id', array_filter(array_column($this->receipt_details['modules'], 'payment_id')));
    }

    public function isFullAdvance(): bool
    {
        return ($this->receipt_details['plan'] ?? 'full') === 'full';
    }
}
