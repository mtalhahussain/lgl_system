<?php

namespace App\Console\Commands;

use App\Services\FeeReminderService;
use App\Support\BranchContext;
use Illuminate\Console\Command;

class SendFeeReminders extends Command
{
    protected $signature = 'fees:whatsapp-reminders';

    protected $description = 'Send WhatsApp fee reminders for installments due soon or today (each reminder once)';

    public function handle(FeeReminderService $reminders): int
    {
        $enabled = $reminders->enabledBranches();
        if ($enabled === []) {
            $this->warn('WhatsApp reminders are switched off (Settings, and each branch on Admin > WhatsApp Reminders).');

            return self::FAILURE;
        }
        $ready = array_keys(array_filter($enabled, fn ($profile) => $profile->configured()));
        foreach (array_diff(array_keys($enabled), $ready) as $branchId) {
            $this->warn('Branch '.BranchContext::labelFor($branchId).': reminders are on but its WhatsApp account is not configured.');
        }
        if ($ready === []) {
            $this->error('WhatsApp is not configured. Set WHATSAPP_TOKEN and WHATSAPP_PHONE_NUMBER_ID in .env (or each branch\'s own account).');

            return self::FAILURE;
        }
        $totals = $reminders->sendDue($ready);
        $this->info("WhatsApp reminders: {$totals['sent']} sent, {$totals['failed']} failed, {$totals['skipped']} already sent.");

        return $totals['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
