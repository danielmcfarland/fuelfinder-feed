<?php

namespace App\FuelFinder;

use App\Models\FetchRun;
use App\Models\Station;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fetches forecourts and prices from Fuel Finder and writes every price to
 * price_readings, then points current_prices at the newest reading of each.
 */
class Fetcher
{
    public function __construct(private Client $client, private array $config) {}

    public static function fromConfig(): self
    {
        return new self(Client::fromConfig(), config('fuelfinder'));
    }

    public function run(): FetchRun
    {
        $run = FetchRun::create(['status' => 'running', 'started_at' => now()]);

        try {
            $this->refreshStations($run);

            $prices = $this->client->prices();
            $count = DB::transaction(fn () => $this->writePrices($run, $prices));
            if ($count === 0) {
                throw new ApiException('Fuel Finder returned no usable prices; keeping the previous ones');
            }

            $run->update(['status' => 'success', 'finished_at' => now(), 'price_count' => $count]);
            Log::info("Fetch {$run->id}: wrote {$count} prices");
        } catch (Throwable $e) {
            $run->update(['status' => 'failed', 'finished_at' => now(), 'error' => $e->getMessage()]);
            Log::error("Fetch {$run->id} failed: {$e->getMessage()}");
            throw $e;
        }

        return $run;
    }

    private function stationsAreStale(): bool
    {
        $lastSeen = Station::max('last_seen_at');

        return ! $lastSeen
            || CarbonImmutable::parse($lastSeen)->lt(now()->subHours($this->config['station_refresh_hours']));
    }

    private function refreshStations(FetchRun $run): void
    {
        if (! $this->stationsAreStale()) {
            return;
        }

        try {
            $stations = $this->client->stations();
        } catch (ApiException $e) {
            if ($e instanceof AuthLockoutException || ! Station::exists()) {
                throw $e;
            }
            // Forecourt details change rarely: keep the stored list and still
            // fetch prices. The list is retried on the next run.
            Log::warning('Forecourt refresh failed, using '.Station::count()." stored forecourts: {$e->getMessage()}");

            return;
        }

        $seen = now();
        $rows = [];
        foreach ($stations as $site) {
            if (! is_array($site) || empty($site['node_id'])) {
                continue;
            }
            $loc = is_array($site['location'] ?? null) ? $site['location'] : [];
            $rows[] = [
                'node_id' => (string) $site['node_id'],
                'trading_name' => self::str($site['trading_name'] ?? null),
                'brand_name' => self::str($site['brand_name'] ?? null),
                'address_line_1' => self::str($loc['address_line_1'] ?? null),
                'address_line_2' => self::str($loc['address_line_2'] ?? null),
                'city' => self::str($loc['city'] ?? null),
                'postcode' => self::str($loc['postcode'] ?? null),
                'latitude' => self::float($loc['latitude'] ?? null),
                'longitude' => self::float($loc['longitude'] ?? null),
                'temporary_closure' => (bool) ($site['temporary_closure'] ?? false),
                'permanent_closure' => (bool) ($site['permanent_closure'] ?? false),
                'raw' => json_encode($site),
                'last_seen_at' => $seen,
            ];
        }
        if ($rows === []) {
            Log::warning('Fuel Finder returned no forecourts; keeping the stored list');

            return;
        }

        DB::transaction(function () use ($rows) {
            foreach (array_chunk($rows, 200) as $chunk) {
                Station::upsert($chunk, ['node_id'], array_keys(array_diff_key($chunk[0], ['node_id' => 0])));
            }
        });
        $run->update(['stations_refreshed' => true, 'station_count' => count($rows)]);
        Log::info('Fetched '.count($rows).' forecourts');
    }

    private function writePrices(FetchRun $run, array $prices): int
    {
        $fetchedAt = now()->format('Y-m-d H:i:s');
        $count = 0;
        $rows = [];
        $flush = function () use (&$rows) {
            if ($rows) {
                DB::table('price_readings')->insert($rows);
                $rows = [];
            }
        };

        foreach ($prices as $entry) {
            if (! is_array($entry) || empty($entry['node_id']) || ! is_array($entry['fuel_prices'] ?? null)) {
                continue;
            }
            foreach ($entry['fuel_prices'] as $fp) {
                $fuel = strtoupper(trim((string) ($fp['fuel_type'] ?? '')));
                $price = self::float($fp['price'] ?? null);
                if ($fuel === '' || $price === null || $price <= 0) {
                    continue;
                }
                $rows[] = [
                    'fetch_run_id' => $run->id,
                    'node_id' => (string) $entry['node_id'],
                    'fuel_type' => $fuel,
                    'price' => round($price, 3),
                    'price_updated_at' => self::time($fp['price_last_updated'] ?? $fp['price_change_effective_timestamp'] ?? null),
                    'fetched_at' => $fetchedAt,
                ];
                $count++;
                if (count($rows) >= 500) {
                    $flush();
                }
            }
        }
        $flush();

        // Point current_prices at the newest reading of each station and fuel.
        DB::statement('
            INSERT INTO current_prices (node_id, fuel_type, price_reading_id, price, price_updated_at, fetched_at)
            SELECT node_id, fuel_type, id, price, price_updated_at, fetched_at
            FROM price_readings
            WHERE id IN (SELECT MAX(id) FROM price_readings WHERE fetch_run_id = ? GROUP BY node_id, fuel_type)
            ON CONFLICT (node_id, fuel_type) DO UPDATE SET
                price_reading_id = excluded.price_reading_id,
                price = excluded.price,
                price_updated_at = excluded.price_updated_at,
                fetched_at = excluded.fetched_at
        ', [$run->id]);

        return $count;
    }

    private static function str(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function float(mixed $value): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }
        $number = (float) $value;

        return is_finite($number) ? $number : null;
    }

    private static function time(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse(trim($value), 'UTC')->utc()->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }
}
