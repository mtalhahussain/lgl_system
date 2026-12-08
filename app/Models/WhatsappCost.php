<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Approximate daily WhatsApp spend from Meta pricing_analytics (one row per day, category, type and country). */
class WhatsappCost extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['day' => 'date', 'volume' => 'integer', 'cost' => 'decimal:4'];
    }
}
