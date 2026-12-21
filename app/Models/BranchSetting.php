<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One branch's override of an operational setting; without a row the institute value applies. */
class BranchSetting extends Model
{
    /** Settings a branch may override, with their labels. */
    public const KEYS = ['teacher_free_slot_days' => 'Teacher free slots: days ahead', 'exam_pass_percent' => 'Default exam pass percentage'];

    protected $fillable = ['branch_id', 'key', 'value'];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
