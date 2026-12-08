#!/usr/bin/env python3
"""Bounded SSE staging probe. No mutations, payments, credentials or external dependencies."""
import argparse
import base64
import concurrent.futures
import json
import statistics
import time
import urllib.error
import urllib.parse
import urllib.request
from collections import Counter

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("origin", help="Local or explicitly authorized staging origin, without path")
parser.add_argument("--clients", type=int, choices=(2, 10, 50, 100), default=10)
parser.add_argument("--hold-seconds", type=int, choices=range(0, 31), default=15)
parser.add_argument("--timeout", type=int, choices=range(2, 61), default=25)
parser.add_argument("--allow-remote-staging", action="store_true")
parser.add_argument("--same-id", action="store_true", help="Only for a frozen test snapshot")
parser.add_argument("--expected-version", type=int)
args = parser.parse_args()
origin = urllib.parse.urlsplit(args.origin)
if origin.path not in ("", "/") or origin.query or origin.fragment or origin.username or origin.password or not origin.hostname:
    parser.error("Expected an origin with no credentials, path, query or fragment")
local = origin.hostname in ("localhost", "127.0.0.1", "::1")
if origin.scheme not in ("http", "https") or (not local and (origin.scheme != "https" or not args.allow_remote_staging)):
    parser.error("Remote staging requires HTTPS and explicit --allow-remote-staging; do not test production")
url = args.origin.rstrip("/") + "/natal-2026/events"

# No redirects: never accidentally load-test another host.
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None

def reader():
    start = time.monotonic()
    deadline = start + args.timeout
    first_ms = None
    first_id = None
    last = None
    count = 0
    event = ""
    event_id = ""
    data = []
    try:
        opener = urllib.request.build_opener(NoRedirect(), urllib.request.ProxyHandler({}))
        request = urllib.request.Request(url, headers={"Accept": "text/event-stream", "Cache-Control": "no-cache"})
        with opener.open(request, timeout=args.timeout) as stream:
            if stream.status != 200 or stream.headers.get_content_type() != "text/event-stream":
                raise ValueError("bad HTTP status or content type")
            while time.monotonic() < deadline:
                line = stream.readline(400001)
                if not line:
                    break
                if len(line) > 400000:
                    raise ValueError("oversized SSE line")
                line = line.decode("utf-8").rstrip("\r\n")
                if not line:
                    if event == "unavailable":
                        raise ValueError("server reported unavailable")
                    if event == "reconnect":
                        break
                    if event == "state":
                        envelope = json.loads("\n".join(data))
                        if envelope.get("protocol") != 1:
                            raise ValueError("unsupported envelope")
                        payload = json.loads(base64.b64decode(envelope["payload"], validate=True))
                        # Signature bytes are checked for shape here; cryptographic verification
                        # is covered by the Rust protocol and real-browser tests.
                        if len(base64.b64decode(envelope["signature"], validate=True)) != 64:
                            raise ValueError("bad signature length")
                        version, stamp = payload["version"], payload["view"]["server_time_ms"]
                        if payload["view"]["scene"]["schema"] < 13 or event_id != f"{version}:{stamp}":
                            raise ValueError("snapshot shape or event id mismatch")
                        if last is not None and (version < last[0] or stamp < last[1]):
                            raise ValueError("regressing snapshot")
                        if args.expected_version is not None and version != args.expected_version:
                            raise ValueError("unexpected world version")
                        last = (version, stamp)
                        count += 1
                        if first_ms is None:
                            first_ms = (time.monotonic() - start) * 1000
                            first_id = event_id
                        if args.hold_seconds == 0 or time.monotonic() - start >= args.hold_seconds:
                            break
                    event, event_id, data = "", "", []
                elif line.startswith("event:"):
                    event = line[6:].strip()
                elif line.startswith("id:"):
                    event_id = line[3:].strip()
                elif line.startswith("data:"):
                    data.append(line[5:].lstrip())
        if first_ms is None:
            raise ValueError("no state event")
        return {"ok": True, "first_ms": first_ms, "first_id": first_id, "events": count}
    except urllib.error.HTTPError as exc:
        return {"ok": False, "reason": f"HTTP {exc.code}"}
    except Exception as exc:
        return {"ok": False, "reason": type(exc).__name__ + ": " + str(exc)[:120]}

with concurrent.futures.ThreadPoolExecutor(max_workers=args.clients) as pool:
    results = list(pool.map(lambda _: reader(), range(args.clients)))
good = [r for r in results if r["ok"]]
errors = Counter(r["reason"] for r in results if not r["ok"])
latencies = sorted(r["first_ms"] for r in good)
ids = set(r["first_id"] for r in good)
if args.same_id and len(ids) != 1:
    errors["viewers did not receive identical frozen state"] += 1
report = {
    "clients": args.clients, "successes": len(good), "failures": dict(errors),
    "first_state_ms_median": round(statistics.median(latencies), 1) if latencies else None,
    "first_state_ms_p95": round(latencies[min(len(latencies)-1, (95*len(latencies)+99)//100-1)], 1) if latencies else None,
    "state_events": sum(r["events"] for r in good),
    "distinct_initial_ids": len(ids),
}
print(json.dumps(report, indent=2))
raise SystemExit(0 if len(good) == args.clients and not errors else 1)
