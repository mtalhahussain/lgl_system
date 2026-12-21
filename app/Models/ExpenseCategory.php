<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Institute-wide expense category (Rent, Utilities, …). Categories in use are deactivated, never deleted. */
class ExpenseCategory extends Model
{
    protected $fillable = ['name', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function expenses()
    {
        return $this->hasMany(Expense::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
