<?php

namespace App\Http\Controllers;

use App\FuelFinder\FeedBuilder;
use App\Models\FetchRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

class FeedController extends Controller
{
    private const HEADERS = ['Content-Type' => 'application/json', 'Cache-Control' => 'no-cache'];

    public function feed(): Response|JsonResponse
    {
        $lastSuccess = $this->lastSuccess();
        if (! $lastSuccess) {
            return response()->json(['error' => $this->lastError() ?? 'feed not ready yet'], 503, self::HEADERS);
        }

        // The feed only changes when a fetch succeeds, so build it once per run.
        $body = Cache::remember("feed:{$lastSuccess->id}", now()->addDay(), fn () => json_encode(
            FeedBuilder::fromConfig()->build($lastSuccess),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));

        return response($body, 200, self::HEADERS);
    }

    public function health(): JsonResponse
    {
        $lastSuccess = $this->lastSuccess();
        $lastRun = $this->ready() ? FetchRun::whereIn('status', ['success', 'failed'])->latest('id')->first() : null;
        $lastError = $lastRun?->status === 'failed' ? $lastRun->error : null;
        $ok = $lastSuccess !== null && $lastError === null;

        return response()->json([
            'ok' => $ok,
            'last_success' => $lastSuccess?->finished_at?->toIso8601String(),
            'last_prices' => $lastSuccess?->price_count,
            'last_error' => $lastError,
            'feed' => '/fuel_prices_data.json',
        ], $ok ? 200 : 503, ['Cache-Control' => 'no-cache'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    private function ready(): bool
    {
        try {
            return Schema::hasTable('fetch_runs');
        } catch (Throwable) {
            return false; // no database file yet: the scheduler hasn't started
        }
    }

    private function lastSuccess(): ?FetchRun
    {
        return $this->ready() ? FetchRun::lastSuccess() : null;
    }

    private function lastError(): ?string
    {
        return $this->ready() ? FetchRun::where('status', 'failed')->latest('id')->value('error') : null;
    }
}
