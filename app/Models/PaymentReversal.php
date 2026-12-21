<?php

namespace App\Models;

use App\Models\Concerns\ScopedByBranchParent;
use Illuminate\Database\Eloquent\Model;

class PaymentReversal extends Model
{
    use ScopedByBranchParent;

    protected function branchParent(): array
    {
        return ['payment_id', Payment::class];
    }

    public $timestamps = false;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Reversals are immutable.'));
        static::deleting(fn () => throw new \LogicException('Reversals cannot be deleted.'));
    }

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }
}
