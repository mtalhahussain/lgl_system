<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * WhatsApp account choice and reminder schedule of one branch. Mode "institute" uses the .env account,
 * "branch" shares another branch's own account, "own" uses this branch's own Meta number. Secrets are
 * never stored here: tokens and app secrets stay in .env, keyed by branch code.
 */
class BranchWhatsAppSetting extends Model
{
    public const MODES = ['institute' => 'Institute account', 'branch' => "Another branch's account", 'own' => 'Own account'];

    protected $table = 'branch_whatsapp_settings';

    protected $fillable = ['branch_id', 'mode', 'source_branch_id', 'phone_number_id', 'business_account_id', 'display_number',
        'template_name', 'template_language', 'reminders_enabled', 'days_before', 'send_on_due_date'];

    protected function casts(): array
    {
        return ['reminders_enabled' => 'boolean', 'days_before' => 'integer', 'send_on_due_date' => 'boolean'];
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function source()
    {
        return $this->belongsTo(Branch::class, 'source_branch_id');
    }
}
