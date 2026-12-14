"""Minimal fake of the Fuel Finder API for local testing."""
import json
import sys
from datetime import datetime, timedelta, timezone
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlparse

NOW = datetime.now(timezone.utc)
STATIONS, PRICES = [], []
for i in range(612):  # two batches: 500 + 112
    node = f"node{i:04d}"
    STATIONS.append({
        "node_id": node, "trading_name": f"Site {i}", "brand_name": "BP" if i % 3 == 0 else "ESSO",
        "temporary_closure": i == 7, "permanent_closure": i == 8,
        "location": {"address_line_1": f"{i} High Street", "address_line_2": None, "city": "Leeds",
                     "postcode": "LS1 4AB" if i < 3 else f"LS{i % 20} {i % 9}XY",
                     "latitude": 53.79 + i / 10000, "longitude": -1.54},
    })
    PRICES.append({"node_id": node, "trading_name": f"Site {i}", "fuel_prices": [
        {"fuel_type": "E10", "price": "0134.9000", "price_last_updated": NOW.isoformat()},
        {"fuel_type": "B7_STANDARD", "price": "0141.9000", "price_last_updated": NOW.isoformat()},
        {"fuel_type": "B7_PREMIUM", "price": "0159.9000", "price_last_updated": NOW.isoformat()},
        {"fuel_type": "E5", "price": "0149.9000",
         "price_last_updated": (NOW - timedelta(days=60)).isoformat() if i == 0 else NOW.isoformat()},
        {"fuel_type": "HVO", "price": None},
    ]})

TOKEN = "tok123"


class H(BaseHTTPRequestHandler):
    def _json(self, status, obj):
        body = json.dumps(obj).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_POST(self):
        body = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        if self.path.endswith("/oauth/generate_access_token") and body.get("client_secret") == "secret":
            return self._json(200, {"success": True, "data": {"access_token": TOKEN, "expires_in": 3600}})
        self._json(401, {"error": "bad creds"})

    def do_GET(self):
        if self.headers.get("Authorization") != f"Bearer {TOKEN}":
            return self._json(401, {"error": "unauthorised"})
        url = urlparse(self.path)
        batch = int(parse_qs(url.query).get("batch-number", ["1"])[0])
        data = {"/api/v1/pfs": STATIONS, "/api/v1/pfs/fuel-prices": PRICES}.get(url.path)
        if data is None:
            return self._json(404, {})
        page = data[(batch - 1) * 500: batch * 500]
        if not page:
            return self._json(404, {"error": "batch not found"})
        self._json(200, page)

    def log_message(self, *a):
        pass


if __name__ == "__main__":
    ThreadingHTTPServer(("127.0.0.1", int(sys.argv[1])), H).serve_forever()
