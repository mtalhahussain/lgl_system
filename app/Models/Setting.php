<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    use HasFactory;

    protected $fillable = [
        'key',
        'value',
        'type',
        'group',
        'label',
        'description',
        'options',
        'is_public'
    ];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'is_public' => 'boolean',
        ];
    }

    /** Days ahead for the Teacher slots panel: the branch's own value, else the institute default. */
    public static function teacherFreeSlotDays(?int $branchId = null): int
    {
        return max(1, min(20, (int) static::forBranch('teacher_free_slot_days', $branchId, 7)));
    }

    /** A branch's override of an operational setting (BranchSetting::KEYS), else the institute value. */
    public static function forBranch(string $key, ?int $branchId, $default = null)
    {
        $value = $branchId ? BranchSetting::where('branch_id', $branchId)->where('key', $key)->value('value') : null;

        return $value ?? static::get($key, $default);
    }

    // Helper method to get setting value
    public static function get($key, $default = null)
    {
        $setting = static::where('key', $key)->first();
        return $setting ? $setting->value : $default;
    }

    // Helper method to set setting value
    public static function set($key, $value)
    {
        return static::updateOrCreate(
            ['key' => $key],
            ['value' => $value]
        );
    }

    // Get typed value based on type
    public function getTypedValueAttribute()
    {
        switch ($this->type) {
            case 'boolean':
                return filter_var($this->value, FILTER_VALIDATE_BOOLEAN);
            case 'number':
                return is_numeric($this->value) ? (float) $this->value : 0;
            case 'json':
                return json_decode($this->value, true);
            default:
                return $this->value;
        }
    }

    // Scopes
    public function scopeByGroup($query, $group)
    {
        return $query->where('group', $group);
    }

    public function scopePublic($query)
    {
        return $query->where('is_public', true);
    }
}
