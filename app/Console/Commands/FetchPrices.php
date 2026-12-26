<?php

namespace App\Console\Commands;

use App\FuelFinder\Fetcher;
use App\Models\FetchRun;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class FetchPrices extends Command
{
    protected $signature = 'fuelfinder:fetch
        {--if-empty : Only fetch when no fetch has succeeded yet (used when the scheduler starts)}';

    protected $description = 'Fetch forecourts and prices from Fuel Finder and store them';

    public function handle(): int
    {
        if ($this->option('if-empty') && FetchRun::lastSuccess()) {
            $this->info('Prices already stored; the next fetch is on the schedule.');

            return self::SUCCESS;
        }

        // The scheduler's withoutOverlapping() only covers scheduled runs; this
        // also covers a manual run or the start-up fetch.
        $lock = Cache::lock('fuelfinder:fetch', 3600);
        if (! $lock->get()) {
            $this->warn('Another fetch is already running.');

            return self::SUCCESS;
        }

        try {
            $run = Fetcher::fromConfig()->run();
            $this->info("Fetch {$run->id}: {$run->price_count} prices".($run->stations_refreshed ? ", {$run->station_count} forecourts" : ''));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error("Fetch failed: {$e->getMessage()}");

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
