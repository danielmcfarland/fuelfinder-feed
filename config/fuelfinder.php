<?php

$list = fn (?string $value) => array_values(array_filter(array_map(
    fn ($part) => strtoupper(str_replace(' ', '', trim($part))),
    explode(',', str_replace(';', ',', (string) $value)),
)));

return [

    /*
    |--------------------------------------------------------------------------
    | Fuel Finder API
    |--------------------------------------------------------------------------
    |
    | Register (free) on the Fuel Finder developer portal for a client ID and
    | secret: https://www.developer.fuel-finder.service.gov.uk/
    |
    */

    'client_id' => env('FUEL_FINDER_CLIENT_ID'),
    'client_secret' => env('FUEL_FINDER_CLIENT_SECRET'),
    'base_url' => rtrim(env('FUEL_FINDER_BASE_URL', 'https://www.fuel-finder.service.gov.uk'), '/'),

    // Seconds to wait for one API response.
    'timeout' => (int) env('REQUEST_TIMEOUT', 60),

    // Retries for a batch that fails with HTTP 5xx, 429 or a network error.
    'retries' => (int) env('REQUEST_RETRIES', 3),

    // Seconds to wait before each retry (the last value repeats).
    'retry_delays' => [5, 20, 60, 120],

    // Safety stop for pagination: 500 records per batch.
    'max_batches' => (int) env('MAX_BATCHES', 100),

    /*
    |--------------------------------------------------------------------------
    | Schedule
    |--------------------------------------------------------------------------
    */

    // When to fetch prices. Default: once an hour, on the hour.
    'fetch_cron' => env('FETCH_CRON', '0 * * * *'),

    // The forecourt list changes rarely: refresh it at most this often.
    'station_refresh_hours' => (int) env('STATION_REFRESH_HOURS', 12),

    // Fetch straight away when the scheduler container starts with no data.
    'fetch_on_start' => filter_var(env('FETCH_ON_START', true), FILTER_VALIDATE_BOOL),

    /*
    |--------------------------------------------------------------------------
    | Pruning
    |--------------------------------------------------------------------------
    |
    | Every fetch writes every price it gets. Pruning deletes readings older
    | than PRUNE_KEEP_DAYS, but never the latest reading for a station and
    | fuel, so the feed is never emptied by pruning.
    |
    */

    'prune_cron' => env('PRUNE_CRON', '30 3 * * *'),
    'prune_keep_days' => (int) env('PRUNE_KEEP_DAYS', 7),
    'prune_vacuum' => filter_var(env('PRUNE_VACUUM', false), FILTER_VALIDATE_BOOL),

    /*
    |--------------------------------------------------------------------------
    | Feed
    |--------------------------------------------------------------------------
    */

    // Prices older than this are left out of the feed; 0 keeps them all.
    'max_price_age_days' => (int) env('MAX_PRICE_AGE_DAYS', 14),

    // Optional area filters, only to make the feed smaller.
    // POSTCODE_PREFIXES=LS,BD,HG1   NEAR=lat,lon,km
    'postcode_prefixes' => $list(env('POSTCODE_PREFIXES')),
    'near' => env('NEAR') ? array_map('floatval', explode(',', env('NEAR'))) : null,

    // Fuel Finder fuel codes -> codes used by the retailer feed format.
    // B10 and HVO have no equivalent in the old format but are passed through
    // under their own codes; consumers that don't know them ignore them.
    'fuel_codes' => [
        'E10' => 'E10',
        'E5' => 'E5',
        'B7_STANDARD' => 'B7',
        'B7' => 'B7',
        'B7_PREMIUM' => 'SDV',
        'SDV' => 'SDV',
        'B10' => 'B10',
        'HVO' => 'HVO',
    ],

];
