# fuelfinder-feed

A small self-hosted service that logs in to the UK Government **Fuel Finder** API
and republishes its prices as a retailer-style `fuel_prices_data.json` feed, the
format from the 2023 CMA scheme. Apps that already read those feeds, such as
[May](https://github.com/dannymcc/may), can use every UK forecourt from Fuel
Finder without being changed.

- Python standard library only, one file, no dependencies
- Gets an OAuth token, pages through `/api/v1/pfs` and `/api/v1/pfs/fuel-prices`
  (500 per batch) and joins the two lists on `node_id`
- Refreshes prices every 30 minutes and forecourt details every 12 hours
  (about 1,600 API calls a day, well inside the limits)
- Leaves out closed forecourts, and any price older than `MAX_PRICE_AGE_DAYS`
- Retries a batch that fails with a server error. If the forecourt list still
  can't be fetched, prices are refreshed against the cached forecourt list
- Caches to disk, so a restart or a Fuel Finder outage still serves the last good
  feed. `last_updated` is the time of the last successful refresh, so May's
  "out of date" check still works if the API goes quiet.

## 1. Get credentials

Register (free) with GOV.UK One Login on the Fuel Finder developer portal:
<https://www.developer.fuel-finder.service.gov.uk/>. You get a **client ID**
and **client secret**.

## 2. Run it

```bash
cp .env.example .env     # then put your client ID and secret in .env
docker compose up -d --build
docker compose logs -f fuelfinder-feed   # look for "Feed refreshed: N forecourts"
```

If you already run May from its own compose file, add just the
`fuelfinder-feed` service to it, so both share a network.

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
| `/fuel_prices_data.json` | The feed (503 until the first refresh succeeds) |
| `/healthz` | Status: forecourt count, last success, last error |

## Configuration

| Variable | Default | |
|---|---|---|
| `FUEL_FINDER_CLIENT_ID` / `FUEL_FINDER_CLIENT_SECRET` | – | Required |
| `FUEL_FINDER_BASE_URL` | `https://www.fuel-finder.service.gov.uk` | |
| `PRICE_REFRESH_MINUTES` | `30` | |
| `STATION_REFRESH_HOURS` | `12` | |
| `MAX_PRICE_AGE_DAYS` | `14` | Older prices are left out; `0` keeps all |
| `POSTCODE_PREFIXES` | all | e.g. `LS,BD,HG1`, only to make the feed smaller |
| `NEAR` | all | `lat,lon,km`, only to make the feed smaller |
| `REQUEST_RETRIES` | `3` | Retries for a batch that gets HTTP 5xx/429 or a network error, with backoff |
| `CACHE_PATH` | `/data/cache.json` | |
| `PORT` / `HOST` | `8080` / `0.0.0.0` | |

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
- Fuel Finder's terms ask anyone displaying the data to present prices fairly and
  not filter them to favour particular suppliers. The area filters here only
  limit geography.
- The API details (endpoints, `batch-number` paging, field names) come from
  existing open-source Fuel Finder clients. If the first refresh fails, check
  `/healthz` and the logs. A schema change would show up there.
