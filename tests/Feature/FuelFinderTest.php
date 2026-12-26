<?php

namespace Tests\Feature;

use App\Models\FetchRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class FuelFinderTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://fuelfinder.test';

    private array $stations = [];

    private array $prices = [];

    /** Batches that answer HTTP 500, as "path:batch" => times left. */
    private array $failures = [];

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        config([
            'fuelfinder.base_url' => self::BASE,
            'fuelfinder.client_id' => 'id',
            'fuelfinder.client_secret' => 'secret',
        ]);
        $this->makeData(134.9);
        Http::fake(fn (Request $request) => $this->fakeApi($request));
    }

    /** 612 forecourts: two batches of 500 and 112, like the real paging. */
    private function makeData(float $e10): void
    {
        $now = now()->toIso8601String();
        $this->stations = $this->prices = [];
        for ($i = 0; $i < 612; $i++) {
            $node = sprintf('node%04d', $i);
            $this->stations[] = [
                'node_id' => $node, 'trading_name' => "Site {$i}", 'brand_name' => $i % 3 ? 'ESSO' : 'BP',
                'temporary_closure' => $i === 7, 'permanent_closure' => $i === 8,
                'location' => [
                    'address_line_1' => "{$i} High Street", 'address_line_2' => null, 'city' => 'Leeds',
                    'postcode' => $i < 3 ? 'LS1 4AB' : 'BD'.($i % 20).' '.($i % 9).'XY',
                    'latitude' => 53.79 + $i / 10000, 'longitude' => -1.54,
                ],
            ];
            $this->prices[] = ['node_id' => $node, 'fuel_prices' => [
                ['fuel_type' => 'E10', 'price' => (string) $e10, 'price_last_updated' => $now],
                ['fuel_type' => 'B7_STANDARD', 'price' => '0141.9000', 'price_last_updated' => $now],
                ['fuel_type' => 'B7_PREMIUM', 'price' => '0159.9000', 'price_last_updated' => $now],
                ['fuel_type' => 'E5', 'price' => '0149.9000',
                    'price_last_updated' => $i === 0 ? now()->subDays(60)->toIso8601String() : $now],
                ['fuel_type' => 'HVO', 'price' => null],
            ]];
        }
    }

    private function fakeApi(Request $request)
    {
        $path = parse_url($request->url(), PHP_URL_PATH);
        if ($path === '/api/v1/oauth/generate_access_token') {
            return $request['client_secret'] === 'secret'
                ? Http::response(['success' => true, 'data' => ['access_token' => 'tok', 'expires_in' => 3600]])
                : Http::response(['error' => 'bad creds'], 401);
        }
        if ($request->header('Authorization') !== ['Bearer tok']) {
            return Http::response(['error' => 'unauthorised'], 401);
        }
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $batch = (int) ($query['batch-number'] ?? 1);
        if (($this->failures["{$path}:{$batch}"] ?? 0) > 0) {
            $this->failures["{$path}:{$batch}"]--;

            return Http::response(['error' => 'boom'], 500);
        }
        $data = ['/api/v1/pfs' => $this->stations, '/api/v1/pfs/fuel-prices' => $this->prices][$path] ?? null;
        $page = array_slice($data ?? [], ($batch - 1) * 500, 500);

        return $page ? Http::response($page) : Http::response(['error' => 'batch not found'], 404);
    }

    public function test_feed_is_unavailable_before_the_first_fetch(): void
    {
        $this->get('/fuel_prices_data.json')->assertStatus(503);
        $this->get('/healthz')->assertStatus(503)->assertJson(['ok' => false]);
    }

    public function test_fetch_stores_every_price_and_serves_the_feed(): void
    {
        $this->artisan('fuelfinder:fetch')->assertSuccessful();

        $this->assertSame(612, DB::table('stations')->count());
        // 4 priced fuels per forecourt; HVO has no price.
        $this->assertSame(612 * 4, DB::table('price_readings')->count());
        $this->assertSame(612 * 4, DB::table('current_prices')->count());

        $feed = $this->get('/fuel_prices_data.json')->assertOk()->json();
        $this->assertCount(610, $feed['stations']); // two closed forecourts left out
        $site = collect($feed['stations'])->firstWhere('site_id', 'node0001');
        $this->assertSame(['E10' => 134.9, 'B7' => 141.9, 'SDV' => 159.9, 'E5' => 149.9], $site['prices']);
        $this->assertSame('1 High Street, Leeds', $site['address']);
        $this->assertSame('LS1 4AB', $site['postcode']);
        $this->assertSame('ESSO', $site['brand']);
        // A 60-day-old price is left out.
        $this->assertArrayNotHasKey('E5', collect($feed['stations'])->firstWhere('site_id', 'node0000')['prices']);

        $this->get('/healthz')->assertOk()->assertJson(['ok' => true, 'last_prices' => 612 * 4]);
    }

    public function test_each_fetch_adds_readings_and_the_feed_uses_the_latest(): void
    {
        $this->artisan('fuelfinder:fetch')->assertSuccessful();
        $this->get('/fuel_prices_data.json')->assertOk();

        $this->travel(1)->hours();
        $this->makeData(129.9);
        $this->artisan('fuelfinder:fetch')->assertSuccessful();

        $this->assertSame(2 * 612 * 4, DB::table('price_readings')->count());
        $this->assertSame(612 * 4, DB::table('current_prices')->count());
        $feed = $this->get('/fuel_prices_data.json')->json();
        $this->assertSame(129.9, collect($feed['stations'])->firstWhere('site_id', 'node0001')['prices']['E10']);
    }

    public function test_forecourts_are_only_refreshed_every_few_hours(): void
    {
        $this->artisan('fuelfinder:fetch')->assertSuccessful();
        $this->travel(30)->minutes();
        $this->artisan('fuelfinder:fetch')->assertSuccessful();

        Http::assertSentCount(1 + 2 + 2 + 2); // token, stations x2, prices x2, prices x2
        $this->assertSame([true, false], FetchRun::orderBy('id')->pluck('stations_refreshed')->all());
    }

    public function test_a_failing_batch_is_retried(): void
    {
        $this->failures['/api/v1/pfs/fuel-prices:2'] = 2;

        $this->artisan('fuelfinder:fetch')->assertSuccessful();

        $this->assertSame(612 * 4, DB::table('price_readings')->count());
        Sleep::assertSleptTimes(2);
    }

    public function test_a_failed_fetch_keeps_the_previous_prices(): void
    {
        $this->artisan('fuelfinder:fetch')->assertSuccessful();
        $this->travel(1)->hours();
        $this->failures['/api/v1/pfs/fuel-prices:1'] = 99;

        $this->artisan('fuelfinder:fetch')->assertFailed();

        $this->assertSame(612 * 4, DB::table('price_readings')->count());
        $this->get('/fuel_prices_data.json')->assertOk()->assertJsonCount(610, 'stations');
        $this->get('/healthz')->assertStatus(503)->assertJson(['ok' => false]);
    }

    public function test_prices_are_fetched_against_stored_forecourts_when_the_list_fails(): void
    {
        $this->artisan('fuelfinder:fetch')->assertSuccessful();
        $this->travel(13)->hours();
        $this->failures['/api/v1/pfs:1'] = 99;

        $this->artisan('fuelfinder:fetch')->assertSuccessful();

        $this->assertSame(2 * 612 * 4, DB::table('price_readings')->count());
    }

    public function test_bad_credentials_lock_out_further_logins(): void
    {
        config(['fuelfinder.client_secret' => 'wrong']);

        $this->artisan('fuelfinder:fetch')->assertFailed();
        $this->artisan('fuelfinder:fetch')->assertFailed();

        Http::assertSentCount(1);
        $this->assertStringContainsString('locked out', FetchRun::latest('id')->value('error'));
    }

    public function test_prune_deletes_old_readings_but_keeps_the_latest(): void
    {
        $this->artisan('fuelfinder:fetch')->assertSuccessful();
        $this->travel(2)->days();
        $this->artisan('fuelfinder:fetch')->assertSuccessful();
        $this->travel(6)->days();
        // This station stops selling diesel: its old diesel reading is still its latest.
        $this->prices[5]['fuel_prices'] = array_slice($this->prices[5]['fuel_prices'], 0, 1);
        $this->artisan('fuelfinder:fetch')->assertSuccessful();

        $this->artisan('fuelfinder:prune')->assertSuccessful();

        // The first run (8 days old) is gone; the second (6 days) and third stay.
        $this->assertSame(2, FetchRun::count());
        $this->assertSame(612 * 4 + (612 * 4 - 3), DB::table('price_readings')->count());
        $this->assertSame(612 * 4, DB::table('current_prices')->count());
        $this->assertSame(0, DB::table('current_prices')
            ->whereNotIn('price_reading_id', DB::table('price_readings')->select('id'))->count());

        $this->travel(8)->days();
        $this->artisan('fuelfinder:prune')->assertSuccessful();
        // Nothing has been fetched for over a week: only each latest reading is
        // left, and no forecourt is deleted while the list can't be refreshed.
        $this->assertSame(612 * 4, DB::table('price_readings')->count());
        $this->assertSame(612, DB::table('stations')->count());
    }

    public function test_area_filters(): void
    {
        config(['fuelfinder.postcode_prefixes' => ['LS1']]);
        $this->artisan('fuelfinder:fetch')->assertSuccessful();

        $this->get('/fuel_prices_data.json')->assertOk()->assertJsonCount(3, 'stations');
    }
}
