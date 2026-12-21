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

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function teachers()
    {
        return $this->belongsToMany(User::class)->withTimestamps();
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
