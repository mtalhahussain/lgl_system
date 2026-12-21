<?php

namespace App\Models;

use App\Models\Concerns\ScopedByBranchParent;
use Illuminate\Database\Eloquent\Model;

class TeacherPayoutReversal extends Model
{
    use ScopedByBranchParent;

    protected function branchParent(): array
    {
        return ['teacher_payout_id', TeacherPayout::class];
    }

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Reversals are immutable.'));
        static::deleting(fn () => throw new \LogicException('Reversals cannot be deleted.'));
    }

    public function payout()
    {
        return $this->belongsTo(TeacherPayout::class, 'teacher_payout_id');
    }
}
