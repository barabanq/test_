<?php

namespace App\Console\Commands;

use App\Services\BillingService;
use Illuminate\Console\Command;

class RunDailyBillingCommand extends Command
{
    protected $signature = 'billing:run {--date= : Billing date YYYY-MM-DD}';
    protected $description = 'Charge all ACTIVE subscribers for the given billing date';

    public function handle(BillingService $billing): int
    {
        $date = $this->option('date') ?: now()->toDateString();
        $summary = $billing->runDailyBilling($date);
        $this->info(json_encode($summary, JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
