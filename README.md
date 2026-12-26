# fuelfinder-feed

A small self-hosted service that caches prices from the UK Government **Fuel
Finder** API and republishes them as a retailer-style `fuel_prices_data.json`
feed, the format from the 2023 CMA scheme. Apps that already read those feeds,
such as [May](https://github.com/dannymcc/may), can use every UK forecourt from
Fuel Finder without being changed.

- [How it works](#how-it-works)
- [Quick start](#quick-start)
- [Point May at it](#point-may-at-it)
- [Day-to-day](#day-to-day): logs, manual fetches, updating, backups
- [Configuration](#configuration)
- [Storage and pruning](#storage-and-pruning)
- [Troubleshooting](#troubleshooting)
- [Building and development](#building-and-development)

## How it works

One Docker image, `ghcr.io/danielmcfarland/fuelfinder-feed`, runs as two
containers that share a SQLite database in a volume:

| Container | Does |
|---|---|
| `fuelfinder-scheduler` | Runs the Laravel scheduler. Fetches from Fuel Finder every hour on the hour, and prunes old history once a day |
| `fuelfinder-feed` | Serves the feed and a status page from the database, on port 8080 |

Every fetch:

1. Gets an OAuth token and pages through `/api/v1/pfs/fuel-prices` (500 per
   batch). The forecourt list (`/api/v1/pfs`) is refreshed at most every 12 hours.
2. Writes **every price it gets** to a history table, and updates a table of the
   latest price for each station and fuel. The feed is built from that latest
   price.
3. Retries a batch that fails with a server error. If the forecourt list can't
   be fetched, prices are still fetched against the stored list.

A failed fetch changes nothing, so a restart or a Fuel Finder outage still serves
the last good prices. The feed's `last_updated` is the time of the last
successful fetch, so May's "out of date" check still works if the API goes quiet.
Closed forecourts are left out, and so is any price older than 14 days.

## Quick start

### 1. Get credentials

Register (free) with GOV.UK One Login on the Fuel Finder developer portal:
<https://www.developer.fuel-finder.service.gov.uk/>. You get a **client ID**
and a **client secret**.

### 2. Create the compose file

You don't need to clone this repository. Make a directory, and in it create
`docker-compose.yml`:

```yaml
x-fuelfinder: &fuelfinder
  image: ghcr.io/danielmcfarland/fuelfinder-feed:latest
  restart: unless-stopped
  volumes:
    - fuelfinder_data:/data
  environment:
    - FUEL_FINDER_CLIENT_ID=${FUEL_FINDER_CLIENT_ID}
    - FUEL_FINDER_CLIENT_SECRET=${FUEL_FINDER_CLIENT_SECRET}
    # When to fetch, in cron syntax. Default: hourly, on the hour.
    - FETCH_CRON=0 * * * *
    # Days of price history to keep. The latest price of every station is
    # always kept, however old.
    - PRUNE_KEEP_DAYS=7
    # Optional: only publish forecourts in these postcode areas or districts
    # - POSTCODE_PREFIXES=LS,BD,HG1
    # Optional: or only those within a radius: lat,lon,km
    # - NEAR=53.7997,-1.5492,25

services:
  fuelfinder-feed:
    <<: *fuelfinder
    container_name: fuelfinder-feed
    command: ["web"]
    # Only needed to reach it from outside Docker, for example to check
    # http://localhost:8088/healthz. Apps on the same compose network use
    # http://fuelfinder-feed:8080 and don't need this.
    ports:
      - "8088:8080"

  fuelfinder-scheduler:
    <<: *fuelfinder
    container_name: fuelfinder-scheduler
    command: ["scheduler"]
    healthcheck:
      disable: true

volumes:
  fuelfinder_data:
```

Next to it, create `.env` with your credentials:

```
FUEL_FINDER_CLIENT_ID=your-client-id
FUEL_FINDER_CLIENT_SECRET=your-client-secret
```

Keep `.env` private: it holds your secret.

### 3. Start it

```bash
docker compose up -d
```

The scheduler fetches straight away the first time it starts, which takes a
minute or two. Watch for it:

```bash
docker compose logs -f fuelfinder-scheduler
```

You should see `Fetch 1: wrote N prices`. Then check the status page:

```bash
curl http://localhost:8088/healthz
```

It answers `"ok": true` once a fetch has succeeded. The feed is at
<http://localhost:8088/fuel_prices_data.json>.

> **Image not found or `denied`?** New packages on ghcr.io start out private.
> Either make the package public (on GitHub: your profile → **Packages** →
> `fuelfinder-feed` → **Package settings** → **Change visibility**), or log in
> first with a personal access token that has the `read:packages` scope:
> `docker login ghcr.io -u <github-username>`.

### Running it with May

If May runs from its own compose file, add the two services and the
`fuelfinder_data` volume to that file instead, so they share a network and May
can reach `http://fuelfinder-feed:8080`. Put the two `FUEL_FINDER_*` lines in
May's `.env`.

## Point May at it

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

If `sqlite3` isn't in the image, run the same SQL with Python:

```bash
docker exec -it may python -c "import sqlite3; c=sqlite3.connect('/app/data/may.db'); c.execute(\"UPDATE fuel_stations SET price_source=NULL, external_id=NULL WHERE price_source='uk_fuel_prices'\"); c.commit()"
```

The next refresh matches them again by postcode and links them to their Fuel
Finder IDs.

## Day-to-day

**Logs**

```bash
docker compose logs -f fuelfinder-scheduler
```

```bash
docker compose logs -f fuelfinder-feed
```

**Fetch now**, without waiting for the next hour:

```bash
docker compose exec fuelfinder-scheduler php artisan fuelfinder:fetch
```

**Prune now**, for example keeping 3 days and giving the space back to the disk:

```bash
docker compose exec fuelfinder-scheduler php artisan fuelfinder:prune --days=3 --vacuum
```

**See the schedule:**

```bash
docker compose exec fuelfinder-scheduler php artisan schedule:list
```

**Update to the latest image.** The database schema is migrated automatically
when the containers start.

```bash
docker compose pull
```

```bash
docker compose up -d
```

To stay on a fixed release instead of `latest`, use a version tag in `image:`,
for example `ghcr.io/danielmcfarland/fuelfinder-feed:1.2.0`.

**Back up the database.** This makes a consistent copy while the service keeps
running, replacing any earlier backup:

```bash
docker compose exec fuelfinder-scheduler php -r '@unlink("/data/backup.sqlite"); $db = new SQLite3("/data/fuelfinder.sqlite"); exit($db->exec("VACUUM INTO \"/data/backup.sqlite\"") ? 0 : 1);'
```

```bash
docker compose cp fuelfinder-scheduler:/data/backup.sqlite ./fuelfinder-backup.sqlite
```

Everything in the database comes from Fuel Finder, so losing it only loses the
price history: delete the volume and the next start fetches afresh.

## Configuration

Set these under `environment:` in the compose file. Both containers get the
same settings from the shared block, so you don't need to think about which
container reads which.

| Variable | Default | |
|---|---|---|
| `FUEL_FINDER_CLIENT_ID` / `FUEL_FINDER_CLIENT_SECRET` | – | Required |
| `FETCH_CRON` | `0 * * * *` | When to fetch prices: hourly, on the hour |
| `FETCH_ON_START` | `true` | Fetch when the scheduler starts, if nothing is stored yet |
| `STATION_REFRESH_HOURS` | `12` | Refresh the forecourt list at most this often |
| `PRUNE_CRON` | `30 3 * * *` | When to prune: daily at 03:30 UTC |
| `PRUNE_KEEP_DAYS` | `7` | Days of price history to keep |
| `PRUNE_VACUUM` | `false` | Run `VACUUM` after pruning, to shrink the file |
| `MAX_PRICE_AGE_DAYS` | `14` | Older prices are left out of the feed; `0` keeps all |
| `POSTCODE_PREFIXES` | all | e.g. `LS,BD,HG1`, only to make the feed smaller |
| `NEAR` | all | `lat,lon,km`, only to make the feed smaller |
| `REQUEST_RETRIES` | `3` | Retries for a batch that gets HTTP 5xx/429 or a network error, with backoff |
| `REQUEST_TIMEOUT` | `60` | Seconds to wait for one API response |
| `FUEL_FINDER_BASE_URL` | `https://www.fuel-finder.service.gov.uk` | |
| `DB_DATABASE` | `/data/fuelfinder.sqlite` | |
| `PORT` | `8080` | Port the feed container listens on |

Cron times are in UTC.

### Endpoints

| Path | What |
|---|---|
| `/fuel_prices_data.json` | The feed. Also at `/feed.json`. 503 until the first fetch succeeds |
| `/healthz` | Status: last success, price count, last error. 503 if the last fetch failed |
| `/up` | Liveness only, used by the container healthcheck |

### Fuel codes

| Fuel Finder | Feed | May |
|---|---|---|
| `E10` | `E10` | petrol |
| `E5` | `E5` | premium petrol |
| `B7_STANDARD` | `B7` | diesel |
| `B7_PREMIUM` | `SDV` | premium diesel |
| `B10`, `HVO` | passed through | ignored |

Prices are in pence per litre, as in the original feeds.

## Storage and pruning

The database is `/data/fuelfinder.sqlite` in the `fuelfinder_data` volume:

| Table | What |
|---|---|
| `price_readings` | Every price from every fetch: the history |
| `current_prices` | The latest reading for each station and fuel, which the feed is built from |
| `stations` | Forecourts, with the raw API record |
| `fetch_runs` | One row per fetch: status, counts, error |

Each fetch adds about four rows per forecourt, roughly 30,000 rows an hour for
the whole UK. With the default 7 days kept, expect the file to settle at a few
hundred MB. Lower `PRUNE_KEEP_DAYS` if that's too much.

The daily prune:

- deletes readings older than `PRUNE_KEEP_DAYS`, but never the latest reading
  for a station and fuel, so pruning can't empty the feed
- deletes forecourts that haven't appeared in the Fuel Finder list for that long,
  but only if the list has been fetched since, so an API outage deletes nothing

SQLite reuses the freed space for new readings, so the file stops growing rather
than shrinking. To shrink it, run the prune with `--vacuum` or set
`PRUNE_VACUUM=true`.

## Troubleshooting

**`/healthz` says `"ok": false`.** Its `last_error` says why. Look at the
scheduler logs for detail.

**`Fuel Finder rejected the credentials`.** Check the client ID and secret in
`.env`, then `docker compose up -d` to apply the change. After a failed login,
Fuel Finder locks the credentials out for about 5 minutes, so the service waits
6 minutes before it tries again.

**`FUEL_FINDER_CLIENT_ID and FUEL_FINDER_CLIENT_SECRET must be set`.** The
`.env` file isn't next to `docker-compose.yml`, or the names in it are spelt
differently.

**`attempt to write a readonly database` or `unable to open database file`.**
The containers run as `www-data` (uid 33). A named volume, as in the compose
file above, is set up for you. If you bind-mount a host directory instead, make
it writable first: `sudo chown 33:33 ./data`.

**The feed is a few hours old.** `last_updated` only moves when a fetch
succeeds. Check `/healthz` and the scheduler logs.

**A fetch fails partway with HTTP 500.** Fuel Finder sometimes fails a single
batch. Each batch is retried 3 times with backoff before the fetch gives up, and
the next hourly fetch tries again. The previous prices are served meanwhile.

The API details (endpoints, `batch-number` paging, field names) come from
existing open-source Fuel Finder clients. If fetches start failing with errors
about unexpected responses, the API may have changed.

## Notes

- Keep the service on your internal network. It has no authentication of its own.
- Fuel Finder's terms ask anyone displaying the data to present prices fairly and
  not filter them to favour particular suppliers. The area filters here only
  limit geography.

## Building and development

The `docker-compose.yml` in this repository can also build the image locally:

```bash
git clone https://github.com/danielmcfarland/fuelfinder-feed.git
```

```bash
cd fuelfinder-feed && cp .env.example .env
```

```bash
docker compose up -d --build
```

Run the tests (PHP 8.3+ with `pdo_sqlite`):

```bash
composer install
```

```bash
php artisan test
```

GitHub Actions runs the tests, then builds `linux/amd64` and `linux/arm64`
images and pushes them to `ghcr.io/danielmcfarland/fuelfinder-feed`:

| Event | Tags |
|---|---|
| Push to `main` | `latest`, `sha-<commit>` |
| Tag `v1.2.3` | `1.2.3`, `1.2`, `sha-<commit>` |
| Pull request | built, not pushed |
