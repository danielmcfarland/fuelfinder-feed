<?php

namespace App\Console\Commands;

use App\FuelFinder\Pruner;
use Illuminate\Console\Command;

class PrunePrices extends Command
{
    protected $signature = 'fuelfinder:prune
        {--days= : Keep this many days of history (default PRUNE_KEEP_DAYS)}
        {--vacuum : Run VACUUM afterwards to give the space back to the disk}';

    protected $description = 'Delete old price history, keeping the latest price of every station';

    public function handle(): int
    {
        $days = $this->option('days') !== null ? (int) $this->option('days') : null;
        $result = Pruner::fromConfig()->prune($days, $this->option('vacuum') ?: null);

        $this->info("Pruned {$result['readings']} readings, {$result['runs']} fetch runs, {$result['stations']} forecourts");

        return self::SUCCESS;
    }
}
