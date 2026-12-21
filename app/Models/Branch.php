<?php

namespace App\Models;

use App\Support\BranchBackfill;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Branch extends Model
{
    protected $fillable = ['name', 'code', 'address', 'phone', 'email', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** The initial branch existing records were mapped to (first by id). */
    public static function defaultId(): int
    {
        return BranchBackfill::defaultBranchId();
    }

    /** Prefix for new receipt/voucher numbers ("ISB-"); existing numbers are never changed. */
    public static function receiptPrefix(?int $branchId): string
    {
        $code = $branchId ? static::whereKey($branchId)->value('code') : null;

        return $code ? $code.'-' : '';
    }

    /** Branch contact snapshot stored on new receipts, so later edits do not rewrite issued receipts. */
    public static function receiptDetails(?int $branchId): ?array
    {
        $branch = $branchId ? static::find($branchId) : null;

        return $branch ? $branch->only(['name', 'code', 'address', 'phone', 'email']) : null;
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function teachers()
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    /** WhatsApp account choice and reminder schedule (none = institute account and defaults). */
    public function whatsapp()
    {
        return $this->hasOne(BranchWhatsAppSetting::class);
    }

    public function courseFees()
    {
        return $this->hasMany(BranchCourseFee::class);
    }

    /** Records owned by this branch, per table. Any history blocks deletion. */
    public function historyCounts(): array
    {
        $counts = [];
        foreach ([...BranchBackfill::TABLES, 'users', 'branch_course_fees', 'branch_user'] as $table) {
            $counts[$table] = DB::table($table)->where('branch_id', $this->id)->count();
        }

        return array_filter($counts);
    }

    public function hasHistory(): bool
    {
        return $this->historyCounts() !== [];
    }
}
