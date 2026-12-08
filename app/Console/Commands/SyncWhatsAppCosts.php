<?php

namespace App\Console\Commands;

use App\Services\WhatsAppCostService;
use App\Services\WhatsAppService;
use Illuminate\Console\Command;

class SyncWhatsAppCosts extends Command
{
    protected $signature = 'whatsapp:sync-costs {--days=35 : How many recent days to re-read (max 365)}';

    protected $description = "Read Meta's approximate daily WhatsApp spend (pricing_analytics) into the app";

    public function handle(WhatsAppCostService $costs, WhatsAppService $whatsApp): int
    {
        if (! $whatsApp->analyticsConfigured()) {
            $this->warn('Skipped: set WHATSAPP_TOKEN and WHATSAPP_BUSINESS_ACCOUNT_ID in .env to read WhatsApp spend.');

            return self::FAILURE;
        }
        try {
            $result = $costs->sync((int) $this->option('days'));
        } catch (\RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info("WhatsApp spend: {$result['rows']} rows for the last {$result['days']} days".($result['currency'] ? " ({$result['currency']})" : '').'.');

        return self::SUCCESS;
    }
}
