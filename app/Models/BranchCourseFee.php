<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BranchCourseFee extends Model
{
    protected $fillable = ['branch_id', 'course_id', 'total_fee'];

    protected function casts(): array
    {
        return ['total_fee' => 'decimal:2'];
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function course()
    {
        return $this->belongsTo(Course::class);
    }
}
