<?php

namespace App\Console\Commands;

use App\Services\WhatsAppCostService;
use App\Support\BranchContext;
use App\Support\WhatsAppProfile;
use Illuminate\Console\Command;

class SyncWhatsAppCosts extends Command
{
    protected $signature = 'whatsapp:sync-costs {--days=35 : How many recent days to re-read (max 365)}';

    protected $description = "Read Meta's approximate daily WhatsApp spend (pricing_analytics) into the app";

    /** Institute account and every branch's own account, each read once with its own token and business account. */
    public function handle(WhatsAppCostService $costs): int
    {
        $accounts = array_filter(WhatsAppProfile::accounts(), fn (WhatsAppProfile $profile) => $profile->analyticsConfigured());
        if ($accounts === []) {
            $this->warn('Skipped: set WHATSAPP_TOKEN and WHATSAPP_BUSINESS_ACCOUNT_ID in .env (or a branch\'s business account id) to read WhatsApp spend.');

            return self::FAILURE;
        }
        $failed = false;
        foreach ($accounts as $profile) {
            $label = $profile->accountBranchId === null ? 'Institute account' : BranchContext::labelFor($profile->accountBranchId).' account';
            try {
                $result = $costs->sync((int) $this->option('days'), $profile);
            } catch (\RuntimeException $exception) {
                $this->error($label.': '.$exception->getMessage());
                $failed = true;

                continue;
            }
            $this->info("{$label}: WhatsApp spend {$result['rows']} rows for the last {$result['days']} days".($result['currency'] ? " ({$result['currency']})" : '').'.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
