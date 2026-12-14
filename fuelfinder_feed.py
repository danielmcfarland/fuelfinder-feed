"""
fuelfinder-feed: serve UK Government Fuel Finder prices as a retailer-style
JSON feed (the 2023 CMA "fuel_prices_data.json" format).

Apps that already read the old retailer feeds (such as May) can point at this
service instead and get every UK forecourt from the statutory Fuel Finder
scheme, without needing their own OAuth integration.

Configuration is by environment variable; see README.md. Standard library only.
"""

import json
import logging
import math
import os
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timedelta, timezone
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

log = logging.getLogger("fuelfinder-feed")

# Fuel Finder fuel codes -> codes used by the retailer feed format.
# B10 and HVO have no equivalent in the old format but are passed through
# under their own codes; consumers that don't know them ignore them.
FUEL_CODES = {
    "E10": "E10",
    "E5": "E5",
    "B7_STANDARD": "B7",
    "B7": "B7",
    "B7_PREMIUM": "SDV",
    "SDV": "SDV",
    "B10": "B10",
    "HVO": "HVO",
}

FEED_DATE_FORMAT = "%d/%m/%Y %H:%M:%S"


def env(name, default=None):
    value = os.environ.get(name)
    return value.strip() if value and value.strip() else default


class Config:
    def __init__(self):
        self.client_id = env("FUEL_FINDER_CLIENT_ID")
        self.client_secret = env("FUEL_FINDER_CLIENT_SECRET")
        self.base_url = env("FUEL_FINDER_BASE_URL", "https://www.fuel-finder.service.gov.uk").rstrip("/")
        self.price_refresh = int(env("PRICE_REFRESH_MINUTES", "30")) * 60
        self.station_refresh = int(env("STATION_REFRESH_HOURS", "12")) * 3600
        self.max_price_age_days = int(env("MAX_PRICE_AGE_DAYS", "14"))
        self.cache_path = env("CACHE_PATH", "/data/cache.json")
        self.host = env("HOST", "0.0.0.0")
        self.port = int(env("PORT", "8080"))
        self.timeout = int(env("REQUEST_TIMEOUT", "60"))
        self.max_batches = int(env("MAX_BATCHES", "100"))
        self.retries = int(env("REQUEST_RETRIES", "3"))

        # Optional area filters, only to keep the feed small. Leave both
        # unset to publish every forecourt.
        prefixes = env("POSTCODE_PREFIXES", "")
        self.postcode_prefixes = [
            p.replace(" ", "").upper() for p in prefixes.replace(";", ",").split(",") if p.strip()
        ]
        self.near = None
        near = env("NEAR")  # "lat,lon,radius_km"
        if near:
            lat, lon, radius = (float(x) for x in near.split(","))
            self.near = (lat, lon, radius)


# ----------------------------------------------------------------------
# Fuel Finder API client
# ----------------------------------------------------------------------

class ApiError(Exception):
    pass


class AuthLockout(ApiError):
    """Fuel Finder locks out credentials for ~5 minutes after failed logins."""


class FuelFinderClient:
    USER_AGENT = "fuelfinder-feed/1.0 (+self-hosted)"

    def __init__(self, config):
        self.config = config
        self._token = None
        self._token_expiry = 0.0
        self._lockout_until = 0.0

    def _request(self, method, url, body=None, headers=None):
        data = json.dumps(body).encode() if body is not None else None
        req = urllib.request.Request(url, data=data, method=method)
        req.add_header("Accept", "application/json")
        req.add_header("User-Agent", self.USER_AGENT)
        if data is not None:
            req.add_header("Content-Type", "application/json")
        for key, value in (headers or {}).items():
            req.add_header(key, value)
        try:
            with urllib.request.urlopen(req, timeout=self.config.timeout) as resp:
                return resp.status, resp.read()
        except urllib.error.HTTPError as e:
            return e.code, e.read()
        except (urllib.error.URLError, TimeoutError, OSError) as e:
            raise ApiError(f"{method} {url} failed: {e}") from e

    @staticmethod
    def _unwrap(payload):
        # Responses have been seen both bare and wrapped in {"data": ...}.
        if isinstance(payload, dict) and "data" in payload:
            return payload["data"]
        return payload

    def token(self):
        if self._token and time.time() < self._token_expiry - 60:
            return self._token
        if time.time() < self._lockout_until:
            raise AuthLockout("Fuel Finder login is locked out after a failed attempt; waiting before retrying")
        if not (self.config.client_id and self.config.client_secret):
            raise ApiError("FUEL_FINDER_CLIENT_ID and FUEL_FINDER_CLIENT_SECRET must be set")

        status, raw = self._request(
            "POST",
            f"{self.config.base_url}/api/v1/oauth/generate_access_token",
            {"client_id": self.config.client_id, "client_secret": self.config.client_secret},
        )
        if status in (400, 401, 403, 429):
            # Don't hammer the token endpoint: failed attempts extend the lockout.
            self._lockout_until = time.time() + 6 * 60
            raise AuthLockout(f"Fuel Finder rejected the credentials (HTTP {status}); check client id/secret")
        if status != 200:
            raise ApiError(f"Token endpoint returned HTTP {status}")
        try:
            data = self._unwrap(json.loads(raw))
            self._token = data["access_token"]
            self._token_expiry = time.time() + int(data.get("expires_in", 3600))
        except (ValueError, KeyError, TypeError) as e:
            raise ApiError(f"Unexpected token response: {e}") from e
        return self._token

    # Seconds to wait before each retry of a batch that failed transiently.
    RETRY_DELAYS = (5, 20, 60, 120)

    def _get_batch(self, path, batch):
        """GET one batch, retrying 5xx, 429 and network errors with backoff.

        Fuel Finder occasionally answers a single batch with HTTP 500 (or times
        out) while the rest of the list is fine, so one bad answer shouldn't
        throw away the whole refresh.
        """
        url = f"{self.config.base_url}{path}?" + urllib.parse.urlencode({"batch-number": batch})
        attempts = max(0, self.config.retries) + 1
        for attempt in range(1, attempts + 1):
            try:
                status, raw = self._request("GET", url, headers={"Authorization": f"Bearer {self.token()}"})
                if status == 401:
                    self._token = None
                    status, raw = self._request("GET", url, headers={"Authorization": f"Bearer {self.token()}"})
            except AuthLockout:
                raise
            except ApiError as e:
                problem, status, raw = str(e), None, None
            else:
                if status != 429 and status < 500:
                    return status, raw
                problem = "rate limited (HTTP 429)" if status == 429 else f"HTTP {status}"
            if attempt == attempts:
                raise ApiError(f"{path} batch {batch} returned {problem} after {attempts} attempts")
            delay = self.RETRY_DELAYS[min(attempt - 1, len(self.RETRY_DELAYS) - 1)]
            log.warning("%s batch %d: %s; retrying in %ds (attempt %d of %d)",
                        path, batch, problem, delay, attempt + 1, attempts)
            time.sleep(delay)

    def fetch_all(self, path):
        """Fetch every batch of a paginated endpoint (500 records per batch)."""
        records = []
        for batch in range(1, self.config.max_batches + 1):
            status, raw = self._get_batch(path, batch)
            if status == 404 and batch > 1:
                break  # past the last batch
            if status != 200:
                raise ApiError(f"{path} batch {batch} returned HTTP {status}")
            try:
                page = self._unwrap(json.loads(raw))
            except ValueError as e:
                raise ApiError(f"{path} batch {batch}: invalid JSON") from e
            if not isinstance(page, list) or not page:
                break
            records.extend(page)
            if len(page) < 500:
                break
        else:
            raise ApiError(f"{path}: more than {self.config.max_batches} batches, giving up")
        return records


# ----------------------------------------------------------------------
# Building the feed
# ----------------------------------------------------------------------

def _parse_time(value):
    if not value or not isinstance(value, str):
        return None
    text = value.strip().replace("Z", "+00:00")
    for candidate in (text, text.replace(" ", "T", 1)):
        try:
            parsed = datetime.fromisoformat(candidate)
            return parsed if parsed.tzinfo else parsed.replace(tzinfo=timezone.utc)
        except ValueError:
            continue
    return None


def _float(value):
    try:
        number = float(value)
    except (TypeError, ValueError):
        return None
    return number if math.isfinite(number) else None


def _distance_km(lat1, lon1, lat2, lon2):
    dlat, dlon = math.radians(lat2 - lat1), math.radians(lon2 - lon1)
    a = math.sin(dlat / 2) ** 2 + math.cos(math.radians(lat1)) * math.cos(math.radians(lat2)) * math.sin(dlon / 2) ** 2
    return 2 * 6371.0 * math.asin(math.sqrt(a))


def build_feed(stations_raw, prices_raw, config, now=None):
    """Join forecourts and prices into the retailer feed structure."""
    now = now or datetime.now(timezone.utc)
    oldest = now - timedelta(days=config.max_price_age_days) if config.max_price_age_days > 0 else None

    prices_by_node = {}
    for entry in prices_raw:
        if isinstance(entry, dict) and entry.get("node_id"):
            prices_by_node[str(entry["node_id"])] = entry.get("fuel_prices") or []

    out = []
    for site in stations_raw:
        if not isinstance(site, dict) or not site.get("node_id"):
            continue
        if site.get("permanent_closure") or site.get("temporary_closure"):
            continue
        node_id = str(site["node_id"])
        loc = site.get("location") or {}
        postcode = (loc.get("postcode") or "").strip()
        lat, lon = _float(loc.get("latitude")), _float(loc.get("longitude"))

        if config.postcode_prefixes:
            key = postcode.replace(" ", "").upper()
            if not any(key.startswith(p) for p in config.postcode_prefixes):
                continue
        if config.near:
            if lat is None or lon is None:
                continue
            if _distance_km(config.near[0], config.near[1], lat, lon) > config.near[2]:
                continue

        prices = {}
        for fp in prices_by_node.get(node_id, []):
            code = FUEL_CODES.get(str(fp.get("fuel_type") or "").upper())
            price = _float(fp.get("price"))
            if not code or price is None or price <= 0:
                continue
            updated = _parse_time(fp.get("price_last_updated") or fp.get("price_change_effective_timestamp"))
            if oldest and updated and updated < oldest:
                continue  # don't let a forecourt's months-old price pose as today's
            prices[code] = round(price, 1)
        if not prices:
            continue

        address = ", ".join(
            part.strip() for part in (loc.get("address_line_1"), loc.get("address_line_2"), loc.get("city"))
            if isinstance(part, str) and part.strip()
        )
        out.append({
            "site_id": node_id,
            "brand": site.get("brand_name") or site.get("trading_name"),
            "trading_name": site.get("trading_name"),
            "address": address,
            "postcode": postcode,
            "location": {"latitude": lat, "longitude": lon},
            "prices": prices,
        })

    out.sort(key=lambda s: (s["postcode"], s["site_id"]))
    return out


# ----------------------------------------------------------------------
# State and refresh loop
# ----------------------------------------------------------------------

class FeedState:
    def __init__(self, config):
        self.config = config
        self.lock = threading.Lock()
        self.stations_raw = []
        self.stations_fetched = 0.0
        self.feed_bytes = None
        self.last_success = None  # datetime of the last good price refresh
        self.last_error = None
        self.station_count = 0
        self._load_cache()

    def _load_cache(self):
        try:
            with open(self.config.cache_path) as f:
                cached = json.load(f)
            self.stations_raw = cached.get("stations_raw") or []
            self.stations_fetched = float(cached.get("stations_fetched") or 0)
            if cached.get("feed"):
                self.feed_bytes = json.dumps(cached["feed"]).encode()
                self.station_count = len(cached["feed"].get("stations") or [])
            if cached.get("last_success"):
                self.last_success = datetime.fromisoformat(cached["last_success"])
            log.info("Loaded cache: %d forecourts in feed", self.station_count)
        except FileNotFoundError:
            pass
        except Exception as e:  # a corrupt cache just means a cold start
            log.warning("Ignoring unreadable cache %s: %s", self.config.cache_path, e)

    def _save_cache(self, feed):
        path = self.config.cache_path
        try:
            os.makedirs(os.path.dirname(path) or ".", exist_ok=True)
            tmp = path + ".tmp"
            with open(tmp, "w") as f:
                json.dump({
                    "stations_raw": self.stations_raw,
                    "stations_fetched": self.stations_fetched,
                    "last_success": self.last_success.isoformat(),
                    "feed": feed,
                }, f)
            os.replace(tmp, path)
        except OSError as e:
            log.warning("Could not write cache %s: %s", path, e)

    def refresh(self, client):
        try:
            if not self.stations_raw or time.time() - self.stations_fetched > self.config.station_refresh:
                try:
                    stations = client.fetch_all("/api/v1/pfs")
                except ApiError as e:
                    if not self.stations_raw or isinstance(e, AuthLockout):
                        raise
                    # Forecourt details change rarely: keep the cached list and
                    # still refresh prices. It is retried on the next cycle.
                    log.warning("Forecourt refresh failed, using %d cached forecourts: %s",
                                len(self.stations_raw), e)
                    stations = None
                if stations:
                    self.stations_raw, self.stations_fetched = stations, time.time()
                    log.info("Fetched %d forecourts", len(stations))
            prices = client.fetch_all("/api/v1/pfs/fuel-prices")
            now = datetime.now(timezone.utc)
            stations = build_feed(self.stations_raw, prices, self.config, now=now)
            if not stations:
                raise ApiError("Fuel Finder returned no usable prices; keeping previous feed")
            feed = {
                # The feed's date is when Fuel Finder last answered, so a
                # consumer's own staleness check still works if the API goes away.
                "last_updated": now.strftime(FEED_DATE_FORMAT),
                "source": "UK Government Fuel Finder (Motor Fuel Price (Open Data) Regulations 2025)",
                "stations": stations,
            }
            with self.lock:
                self.feed_bytes = json.dumps(feed).encode()
                self.last_success = now
                self.last_error = None
                self.station_count = len(stations)
            self._save_cache(feed)
            log.info("Feed refreshed: %d forecourts with prices", len(stations))
        except ApiError as e:
            with self.lock:
                self.last_error = str(e)
            log.error("Refresh failed: %s", e)

    def run_forever(self, client):
        while True:
            self.refresh(client)
            time.sleep(self.config.price_refresh)


def make_handler(state):
    class Handler(BaseHTTPRequestHandler):
        server_version = "fuelfinder-feed"

        def _send(self, status, body, content_type="application/json"):
            self.send_response(status)
            self.send_header("Content-Type", content_type)
            self.send_header("Content-Length", str(len(body)))
            self.send_header("Cache-Control", "no-cache")
            self.end_headers()
            if self.command != "HEAD":
                self.wfile.write(body)

        def do_GET(self):
            path = urllib.parse.urlparse(self.path).path.rstrip("/") or "/"
            if path in ("/fuel_prices_data.json", "/feed.json"):
                with state.lock:
                    body = state.feed_bytes
                if body is None:
                    self._send(503, json.dumps({"error": state.last_error or "feed not ready yet"}).encode())
                else:
                    self._send(200, body)
            elif path in ("/healthz", "/status", "/"):
                with state.lock:
                    status = {
                        "ok": state.feed_bytes is not None and state.last_error is None,
                        "forecourts": state.station_count,
                        "last_success": state.last_success.isoformat() if state.last_success else None,
                        "last_error": state.last_error,
                        "feed": "/fuel_prices_data.json",
                    }
                self._send(200 if status["ok"] else 503, json.dumps(status, indent=2).encode())
            else:
                self._send(404, b'{"error": "not found"}')

        do_HEAD = do_GET

        def log_message(self, fmt, *args):
            log.debug("%s %s", self.address_string(), fmt % args)

    return Handler


def main():
    logging.basicConfig(level=env("LOG_LEVEL", "INFO").upper(), format="%(asctime)s %(levelname)s %(message)s")
    config = Config()
    state = FeedState(config)
    client = FuelFinderClient(config)
    threading.Thread(target=state.run_forever, args=(client,), daemon=True).start()
    server = ThreadingHTTPServer((config.host, config.port), make_handler(state))
    log.info("Serving on http://%s:%d/fuel_prices_data.json", config.host, config.port)
    server.serve_forever()


if __name__ == "__main__":
    main()
