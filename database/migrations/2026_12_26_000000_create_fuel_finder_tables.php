<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per fetch from the Fuel Finder API.
        Schema::create('fetch_runs', function (Blueprint $table) {
            $table->id();
            $table->string('status')->default('running'); // running | success | failed
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->boolean('stations_refreshed')->default(false);
            $table->unsignedInteger('station_count')->default(0);
            $table->unsignedInteger('price_count')->default(0);
            $table->text('error')->nullable();
            $table->index(['status', 'id']);
        });

        // Forecourts, upserted from /api/v1/pfs.
        Schema::create('stations', function (Blueprint $table) {
            $table->string('node_id')->primary();
            $table->string('trading_name')->nullable();
            $table->string('brand_name')->nullable();
            $table->string('address_line_1')->nullable();
            $table->string('address_line_2')->nullable();
            $table->string('city')->nullable();
            $table->string('postcode')->nullable();
            $table->double('latitude')->nullable();
            $table->double('longitude')->nullable();
            $table->boolean('temporary_closure')->default(false);
            $table->boolean('permanent_closure')->default(false);
            $table->json('raw')->nullable();
            $table->timestamp('last_seen_at');
        });

        // Every price from every fetch: the history.
        Schema::create('price_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fetch_run_id')->constrained()->cascadeOnDelete();
            $table->string('node_id');
            $table->string('fuel_type');
            $table->decimal('price', 8, 3);
            $table->timestamp('price_updated_at')->nullable();
            $table->timestamp('fetched_at');
            $table->index(['node_id', 'fuel_type', 'id']);
            $table->index('fetched_at');
        });

        // The latest reading for each station and fuel, kept in step with
        // price_readings on every fetch so the feed never scans the history.
        Schema::create('current_prices', function (Blueprint $table) {
            $table->string('node_id');
            $table->string('fuel_type');
            $table->unsignedBigInteger('price_reading_id');
            $table->decimal('price', 8, 3);
            $table->timestamp('price_updated_at')->nullable();
            $table->timestamp('fetched_at');
            $table->primary(['node_id', 'fuel_type']);
            $table->index('price_reading_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('current_prices');
        Schema::dropIfExists('price_readings');
        Schema::dropIfExists('stations');
        Schema::dropIfExists('fetch_runs');
    }
};
