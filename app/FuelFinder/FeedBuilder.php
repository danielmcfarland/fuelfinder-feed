<?php

namespace App\FuelFinder;

use App\Models\FetchRun;
use Illuminate\Support\Facades\DB;

/**
 * Builds the retailer-style feed (the 2023 CMA "fuel_prices_data.json"
 * format) from each station's latest prices.
 */
class FeedBuilder
{
    public const DATE_FORMAT = 'd/m/Y H:i:s';

    public function __construct(private array $config) {}

    public static function fromConfig(): self
    {
        return new self(config('fuelfinder'));
    }

    public function build(FetchRun $lastSuccess): array
    {
        $maxAge = $this->config['max_price_age_days'];
        $oldest = $maxAge > 0 ? now()->subDays($maxAge)->format('Y-m-d H:i:s') : null;
        $codes = $this->config['fuel_codes'];

        $prices = [];
        $query = DB::table('current_prices')->select('node_id', 'fuel_type', 'price', 'price_updated_at');
        foreach ($query->cursor() as $row) {
            $code = $codes[$row->fuel_type] ?? null;
            if (! $code) {
                continue;
            }
            // Don't let a forecourt's months-old price pose as today's.
            if ($oldest && $row->price_updated_at && $row->price_updated_at < $oldest) {
                continue;
            }
            $prices[$row->node_id][$code] = round((float) $row->price, 1);
        }

        $stations = [];
        $query = DB::table('stations')
            ->where('temporary_closure', false)
            ->where('permanent_closure', false)
            ->orderBy('postcode')
            ->orderBy('node_id');
        foreach ($query->cursor() as $site) {
            if (empty($prices[$site->node_id]) || ! $this->inArea($site)) {
                continue;
            }
            $stations[] = [
                'site_id' => $site->node_id,
                'brand' => $site->brand_name ?? $site->trading_name,
                'trading_name' => $site->trading_name,
                'address' => implode(', ', array_filter([$site->address_line_1, $site->address_line_2, $site->city])),
                'postcode' => (string) $site->postcode,
                'location' => [
                    'latitude' => $site->latitude === null ? null : (float) $site->latitude,
                    'longitude' => $site->longitude === null ? null : (float) $site->longitude,
                ],
                'prices' => $prices[$site->node_id],
            ];
        }

        return [
            // The feed's date is when Fuel Finder last answered, so a consumer's
            // own staleness check still works if the API goes away.
            'last_updated' => $lastSuccess->finished_at->utc()->format(self::DATE_FORMAT),
            'source' => 'UK Government Fuel Finder (Motor Fuel Price (Open Data) Regulations 2025)',
            'stations' => $stations,
        ];
    }

    private function inArea(object $site): bool
    {
        if ($prefixes = $this->config['postcode_prefixes']) {
            $key = strtoupper(str_replace(' ', '', (string) $site->postcode));
            if (! array_filter($prefixes, fn ($p) => str_starts_with($key, $p))) {
                return false;
            }
        }
        if ($near = $this->config['near']) {
            if ($site->latitude === null || $site->longitude === null) {
                return false;
            }
            [$lat, $lon, $km] = $near;
            if (self::distanceKm($lat, $lon, (float) $site->latitude, (float) $site->longitude) > $km) {
                return false;
            }
        }

        return true;
    }

    private static function distanceKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;

        return 2 * 6371.0 * asin(sqrt($a));
    }
}
