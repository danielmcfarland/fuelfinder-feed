# fuelfinder-feed

A small self-hosted service that logs in to the UK Government **Fuel Finder** API
and republishes its prices as a retailer-style `fuel_prices_data.json` feed, the
format from the 2023 CMA scheme. Apps that already read those feeds, such as
[May](https://github.com/dannymcc/may), can use every UK forecourt from Fuel
Finder without being changed.

- A Laravel app in one Docker image, published to
  `ghcr.io/danielmcfarland/fuelfinder-feed`, run as two containers:
  - **`fuelfinder-scheduler`** runs the Laravel scheduler. It fetches from Fuel
    Finder once an hour (`FETCH_CRON`) and prunes old history once a day
  - **`fuelfinder-feed`** serves the feed from the database
- Gets an OAuth token, pages through `/api/v1/pfs` and `/api/v1/pfs/fuel-prices`
  (500 per batch) and joins the two lists on `node_id`. Forecourt details are
  refreshed at most every 12 hours
- Caches everything in a SQLite database. **Every fetch writes every price it
  gets** to a history table, and the feed always uses the latest price for each
  station and fuel
- Leaves out closed forecourts, and any price older than `MAX_PRICE_AGE_DAYS`
- Retries a batch that fails with a server error. If the forecourt list still
  can't be fetched, prices are fetched against the stored forecourt list
- A failed fetch changes nothing, so a restart or a Fuel Finder outage still
  serves the last good prices. `last_updated` is the time of the last successful
  fetch, so May's "out of date" check still works if the API goes quiet.

## 1. Get credentials

Register (free) with GOV.UK One Login on the Fuel Finder developer portal:
<https://www.developer.fuel-finder.service.gov.uk/>. You get a **client ID**
and **client secret**.

## 2. Run it

```bash
cp .env.example .env     # then put your client ID and secret in .env
docker compose up -d
docker compose logs -f fuelfinder-scheduler   # look for "Fetch 1: wrote N prices"
```

The scheduler fetches straight away the first time it starts, then every hour on
the hour. To build the image yourself instead of pulling it, run
`docker compose up -d --build`.

If you already run May from its own compose file, add both services (and the
volume) to it, so they share a network.

## 3. Point May at it

In May, open **Settings → Integrations → UK Fuel Prices**, tick *Enable*, and
set the feed list to this one line:

```
Fuel Finder|http://fuelfinder-feed:8080/fuel_prices_data.json
```

The feed list **replaces** May's built-in retailer feeds. Fuel Finder covers every
forecourt, so you don't need them.

Then click **Update UK Prices** on the Fuel Stations page. Each garage needs a
postcode. Where several forecourts share a postcode, May uses the garage's
coordinates, or failing that its address or brand, to choose between them.

### Garages already linked to an old retailer feed

When May matches a garage, it saves that forecourt's ID and from then on matches
by ID only. Fuel Finder uses different IDs (`node_id`), so garages linked to the
old BP feed show as *unmatched* until you clear the link. Back up May first, then:

```bash
docker exec -it may sqlite3 /app/data/may.db \
  "UPDATE fuel_stations SET price_source=NULL, external_id=NULL WHERE price_source='uk_fuel_prices';"
```

If `sqlite3` isn't in the image, run the same SQL with
`docker exec -it may python -c "import sqlite3; c=sqlite3.connect('/app/data/may.db'); c.execute(\"UPDATE fuel_stations SET price_source=NULL, external_id=NULL WHERE price_source='uk_fuel_prices'\"); c.commit()"`.

The next refresh matches them again by postcode and links them to their Fuel Finder IDs.

## Endpoints

| Path | What |
|---|---|
| `/fuel_prices_data.json` | The feed (503 until the first fetch succeeds) |
| `/healthz` | Status: last success, price count, last error (503 if the last fetch failed) |
| `/up` | Liveness only, used by the container healthcheck |

## Storage and pruning

The database is `/data/fuelfinder.sqlite` in the `fuelfinder_data` volume:

| Table | What |
|---|---|
| `price_readings` | Every price from every fetch: the history |
| `current_prices` | The latest reading for each station and fuel, which the feed is built from |
| `stations` | Forecourts, with the raw API record |
| `fetch_runs` | One row per fetch: status, counts, error |

Each fetch adds about four rows per forecourt, so roughly 30,000 rows an hour
for the whole UK. `fuelfinder:prune` runs daily at 03:30. It deletes readings
older than `PRUNE_KEEP_DAYS` (7) but never the latest reading for a station and
fuel. It also deletes forecourts that haven't appeared in the list for that
long, but only if the list has been fetched since. Freed space is reused by new
readings. To give it back to the disk, run with `--vacuum` or set `PRUNE_VACUUM=true`.

You can run the commands by hand:

```bash
docker compose exec fuelfinder-scheduler php artisan fuelfinder:fetch
docker compose exec fuelfinder-scheduler php artisan fuelfinder:prune --days=3 --vacuum
docker compose exec fuelfinder-scheduler php artisan schedule:list
```

## Configuration

| Variable | Default | |
|---|---|---|
| `FUEL_FINDER_CLIENT_ID` / `FUEL_FINDER_CLIENT_SECRET` | – | Required |
| `FUEL_FINDER_BASE_URL` | `https://www.fuel-finder.service.gov.uk` | |
| `FETCH_CRON` | `0 * * * *` | When to fetch prices (hourly) |
| `FETCH_ON_START` | `true` | Fetch when the scheduler starts if nothing is stored yet |
| `STATION_REFRESH_HOURS` | `12` | |
| `PRUNE_CRON` | `30 3 * * *` | When to prune |
| `PRUNE_KEEP_DAYS` | `7` | Days of price history to keep |
| `PRUNE_VACUUM` | `false` | `VACUUM` after pruning |
| `MAX_PRICE_AGE_DAYS` | `14` | Older prices are left out of the feed; `0` keeps all |
| `POSTCODE_PREFIXES` | all | e.g. `LS,BD,HG1`, only to make the feed smaller |
| `NEAR` | all | `lat,lon,km`, only to make the feed smaller |
| `REQUEST_RETRIES` | `3` | Retries for a batch that gets HTTP 5xx/429 or a network error, with backoff |
| `DB_DATABASE` | `/data/fuelfinder.sqlite` | |
| `PORT` | `8080` | |

The schedule variables are read by the scheduler container and the feed
variables by the feed container. The compose file gives both containers the same
settings, so you don't need to think about which is which.

## Images

GitHub Actions runs the tests, then builds `linux/amd64` and `linux/arm64`
images and pushes them to `ghcr.io/danielmcfarland/fuelfinder-feed`:

| Event | Tags |
|---|---|
| Push to `main` | `latest`, `sha-<commit>` |
| Tag `v1.2.3` | `1.2.3`, `1.2`, `sha-<commit>` |
| Pull request | built, not pushed |

## Development

```bash
composer install
php artisan test
```

## Fuel codes

| Fuel Finder | Feed | May |
|---|---|---|
| `E10` | `E10` | petrol |
| `E5` | `E5` | premium petrol |
| `B7_STANDARD` | `B7` | diesel |
| `B7_PREMIUM` | `SDV` | premium diesel |
| `B10`, `HVO` | passed through | ignored |

Prices are in pence per litre, as in the original feeds.

## Notes

- Keep the service on your internal network. It has no authentication of its own.
- The volume must be writable by `www-data` (uid 33). A named volume is set up
  for you. If you bind-mount a directory instead, `chown 33:33` it first.
- Fuel Finder's terms ask anyone displaying the data to present prices fairly and
  not filter them to favour particular suppliers. The area filters here only
  limit geography.
- The API details (endpoints, `batch-number` paging, field names) come from
  existing open-source Fuel Finder clients. If the first refresh fails, check
  `/healthz` and the logs. A schema change would show up there.
