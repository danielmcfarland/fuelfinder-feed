<?php

namespace App\FuelFinder;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

class Client
{
    public const BATCH_SIZE = 500;

    private const TOKEN_KEY = 'fuelfinder:token';

    private const LOCKOUT_KEY = 'fuelfinder:lockout';

    public function __construct(private array $config) {}

    public static function fromConfig(): self
    {
        return new self(config('fuelfinder'));
    }

    /** @return array<int, array> */
    public function stations(): array
    {
        return $this->fetchAll('/api/v1/pfs');
    }

    /** @return array<int, array> */
    public function prices(): array
    {
        return $this->fetchAll('/api/v1/pfs/fuel-prices');
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl($this->config['base_url'])
            ->acceptJson()
            ->withUserAgent('fuelfinder-feed/2.0 (+self-hosted)')
            ->timeout($this->config['timeout']);
    }

    /** Responses have been seen both bare and wrapped in {"data": ...}. */
    private static function unwrap(mixed $payload): mixed
    {
        return is_array($payload) && array_key_exists('data', $payload) ? $payload['data'] : $payload;
    }

    public function token(): string
    {
        if ($token = Cache::get(self::TOKEN_KEY)) {
            return $token;
        }
        if (Cache::has(self::LOCKOUT_KEY)) {
            throw new AuthLockoutException('Fuel Finder login is locked out after a failed attempt; waiting before retrying');
        }
        if (! $this->config['client_id'] || ! $this->config['client_secret']) {
            throw new ApiException('FUEL_FINDER_CLIENT_ID and FUEL_FINDER_CLIENT_SECRET must be set');
        }

        try {
            $response = $this->http()->post('/api/v1/oauth/generate_access_token', [
                'client_id' => $this->config['client_id'],
                'client_secret' => $this->config['client_secret'],
            ]);
        } catch (ConnectionException $e) {
            throw new ApiException("Token request failed: {$e->getMessage()}", previous: $e);
        }

        if (in_array($response->status(), [400, 401, 403, 429], true)) {
            // Don't hammer the token endpoint: failed attempts extend the lockout.
            Cache::put(self::LOCKOUT_KEY, true, now()->addMinutes(6));
            throw new AuthLockoutException("Fuel Finder rejected the credentials (HTTP {$response->status()}); check client id/secret");
        }
        if ($response->status() !== 200) {
            throw new ApiException("Token endpoint returned HTTP {$response->status()}");
        }

        $data = self::unwrap($response->json());
        if (! is_array($data) || empty($data['access_token'])) {
            throw new ApiException('Unexpected token response: no access_token');
        }
        $ttl = max(60, (int) ($data['expires_in'] ?? 3600) - 60);
        Cache::put(self::TOKEN_KEY, $data['access_token'], now()->addSeconds($ttl));

        return $data['access_token'];
    }

    /**
     * GET one batch, retrying 5xx, 429 and network errors with backoff.
     *
     * Fuel Finder occasionally answers a single batch with HTTP 500 (or times
     * out) while the rest of the list is fine, so one bad answer shouldn't
     * throw away the whole fetch.
     */
    private function getBatch(string $path, int $batch): Response
    {
        $attempts = max(0, $this->config['retries']) + 1;
        $delays = $this->config['retry_delays'];

        for ($attempt = 1; ; $attempt++) {
            try {
                $response = $this->http()->withToken($this->token())->get($path, ['batch-number' => $batch]);
                if ($response->status() === 401) {
                    Cache::forget(self::TOKEN_KEY);
                    $response = $this->http()->withToken($this->token())->get($path, ['batch-number' => $batch]);
                }
                if ($response->status() !== 429 && $response->status() < 500) {
                    return $response;
                }
                $problem = $response->status() === 429 ? 'rate limited (HTTP 429)' : "HTTP {$response->status()}";
            } catch (ConnectionException $e) {
                $problem = $e->getMessage();
            }

            if ($attempt >= $attempts) {
                throw new ApiException("{$path} batch {$batch} returned {$problem} after {$attempts} attempts");
            }
            $delay = $delays[min($attempt - 1, count($delays) - 1)];
            Log::warning("{$path} batch {$batch}: {$problem}; retrying in {$delay}s (attempt ".($attempt + 1)." of {$attempts})");
            Sleep::for($delay)->seconds();
        }
    }

    /** Fetch every batch of a paginated endpoint (500 records per batch). */
    public function fetchAll(string $path): array
    {
        $records = [];
        for ($batch = 1; $batch <= $this->config['max_batches']; $batch++) {
            $response = $this->getBatch($path, $batch);
            if ($response->status() === 404 && $batch > 1) {
                return $records; // past the last batch
            }
            if ($response->status() !== 200) {
                throw new ApiException("{$path} batch {$batch} returned HTTP {$response->status()}");
            }
            $page = self::unwrap(json_decode($response->body(), true));
            if (! is_array($page) || ! array_is_list($page) || $page === []) {
                return $records;
            }
            array_push($records, ...$page);
            if (count($page) < self::BATCH_SIZE) {
                return $records;
            }
        }

        throw new ApiException("{$path}: more than {$this->config['max_batches']} batches, giving up");
    }
}
