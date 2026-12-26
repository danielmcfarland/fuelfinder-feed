<?php

namespace App\FuelFinder;

use App\Models\FetchRun;
use App\Models\Station;
use Illuminate\Support\Facades\DB;

/**
 * Deletes old history. The latest reading of each station and fuel (the one
 * current_prices points at) is always kept, so pruning never empties the feed.
 */
class Pruner
{
    private const CHUNK = 5000;

    public function __construct(private array $config) {}

    public static function fromConfig(): self
    {
        return new self(config('fuelfinder'));
    }

    /** @return array{readings: int, runs: int, stations: int} */
    public function prune(?int $keepDays = null, ?bool $vacuum = null): array
    {
        $keepDays ??= $this->config['prune_keep_days'];
        $cutoff = now()->subDays(max(1, $keepDays))->format('Y-m-d H:i:s');

        // Delete in chunks so the fetch (and the feed) aren't locked out for long.
        $readings = 0;
        do {
            $deleted = DB::delete('
                DELETE FROM price_readings WHERE id IN (
                    SELECT id FROM price_readings
                    WHERE fetched_at < ?
                      AND id NOT IN (SELECT price_reading_id FROM current_prices)
                    LIMIT '.self::CHUNK.'
                )', [$cutoff]);
            $readings += $deleted;
        } while ($deleted === self::CHUNK);

        // Old runs with no readings left (failed runs, or fully pruned ones).
        $runs = FetchRun::where('started_at', '<', $cutoff)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('price_readings')->whereColumn('price_readings.fetch_run_id', 'fetch_runs.id'))
            ->delete();

        // Forecourts that have dropped out of Fuel Finder. Only when the list
        // has been refreshed since the cutoff, so an API outage removes nothing.
        $stations = 0;
        if (Station::where('last_seen_at', '>=', $cutoff)->exists()) {
            $gone = Station::where('last_seen_at', '<', $cutoff)->pluck('node_id');
            foreach ($gone->chunk(500) as $chunk) {
                DB::table('current_prices')->whereIn('node_id', $chunk)->delete();
                $stations += Station::whereIn('node_id', $chunk)->delete();
            }
        }

        if ($vacuum ?? $this->config['prune_vacuum']) {
            DB::statement('VACUUM');
        }
        DB::statement('PRAGMA optimize');

        return compact('readings', 'runs', 'stations');
    }
}
