#!/usr/bin/env python3
"""A stand-in for the inventory API, for the end-to-end test of the WordPress plugin. Standard library only.

    MOCK_API_KEY=vb_test... python3 -I mock_api.py [--port 8080] [--record-dir DIR]

POST /api/v1/inventory behaves like VersionBell's (https://versionbell.com/api/docs): Bearer authentication (only
MOCK_API_KEY is valid), the same rules for the body (string lengths in UTF-16 code units), duplicate externalIds
refused, errors as {"error": {"code", "message", "details"}}, and on success the numbers that come from comparing the
list with the previous one of the same project and source (created, updated, unchanged, removed with prune). Every
request is recorded with its headers and body.

GET /connect/site stands for the page of the service where a person presses Allow: it goes straight back to the site with
a code. POST /api/v1/site-connect/exchange gives MOCK_API_KEY for that code, once. Both are left out of the recorded requests, which are the inventories only.
Control endpoints for the test:
    POST /_mock/enqueue    {"status": 402, "body": {...}, "headers": {"Retry-After": "120"}}: the next inventory
                           request gets this answer instead (a queue; each entry is used once)
    GET  /_mock/requests   the recorded requests, summarized; GET /_mock/requests/<n> one in full
    POST /_mock/reset      forget requests, snapshots and queued answers
"""
import argparse
import base64
import hashlib
import json
import os
import re
import secrets
import sys
import threading
import time
import urllib.parse
import uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

COMPONENT_KINDS = {"product", "package", "repo", "wordpress", "os"}
PACKAGE_ECOSYSTEMS = {"npm", "pypi", "composer", "maven", "go", "rubygems", "nuget", "crates", "pub", "hex", "swift"}
WORDPRESS_ECOSYSTEMS = {"wordpress-plugin", "wordpress-theme", "wordpress-core"}
DISTRO_ECOSYSTEM_RE = re.compile(r"^(?:ubuntu|debian):(?:pro:)?[a-z0-9.]{1,20}(?::lts)?$", re.I)
REPO_RE = re.compile(r"^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$")

LOCK = threading.Lock()
STATE = {"requests": [], "snapshots": {}, "queue": [], "codes": {}}
SYSTEM_NAME = "Shop <b>& Co</b>"  # a name is data: the plugin must show it as text


def js_len(s):
    """The length of a text as the service counts it: UTF-16 code units."""
    return len(s.encode("utf-16-le")) // 2


class Issues:
    def __init__(self):
        self.errors, self.notes = [], []

    def err(self, path, message):
        self.errors.append({"path": path, "message": message})

    def string(self, value, path, lo, hi, optional=False, nullable=False):
        if value is None:
            if not nullable:
                self.err(path, "Invalid input: expected string, received null")
            return
        if not isinstance(value, str):
            self.err(path, "Invalid input: expected string, received %s" % type(value).__name__)
            return
        n = js_len(value)
        if n < lo:
            self.err(path, "Too small: expected string to have >=%d characters" % lo)
        if n > hi:
            self.err(path, "Too big: expected string to have <=%d characters" % hi)

    def extra(self, obj, allowed, path):
        for k in obj:
            if k not in allowed:
                self.notes.append("%s/%s: unknown field (the API ignores it)" % (path, k))


def check_key(key, path, issues):
    if not isinstance(key, dict):
        issues.err(path, "Invalid input: expected object")
        return
    kind = key.get("kind")
    if kind == "product":
        issues.string(key.get("vendor"), path + "/vendor", 1, 200)
        issues.string(key.get("product"), path + "/product", 1, 200)
        issues.extra(key, {"kind", "vendor", "product"}, path)
    elif kind == "package":
        eco = key.get("ecosystem")
        if not (isinstance(eco, str) and (eco in PACKAGE_ECOSYSTEMS or DISTRO_ECOSYSTEM_RE.match(eco))):
            issues.err(path + "/ecosystem", "a package ecosystem, or ubuntu:<version> / debian:<version>")
        issues.string(key.get("package"), path + "/package", 1, 300)
        issues.extra(key, {"kind", "ecosystem", "package"}, path)
    elif kind == "repo":
        if not (isinstance(key.get("package"), str) and REPO_RE.match(key["package"])):
            issues.err(path + "/package", "owner/repo")
        issues.extra(key, {"kind", "package"}, path)
    elif kind == "wordpress":
        if key.get("ecosystem") not in WORDPRESS_ECOSYSTEMS:
            issues.err(path + "/ecosystem", "Invalid option: expected one of %s" % "|".join(sorted(WORDPRESS_ECOSYSTEMS)))
        issues.string(key.get("package"), path + "/package", 1, 200)
        issues.extra(key, {"kind", "ecosystem", "package"}, path)
    else:
        issues.err(path + "/kind", "Invalid discriminator value")


def validate(body):
    """The body of a request -> Issues. The API ignores fields it does not know: they are only noted."""
    issues = Issues()
    if not isinstance(body, dict):
        issues.err("", "Invalid input: expected object")
        return issues
    issues.string(body.get("project"), "/project", 1, 120)
    issues.string(body.get("source"), "/source", 1, 100)
    if "prune" in body and not isinstance(body["prune"], bool):
        issues.err("/prune", "Invalid input: expected boolean")
    issues.extra(body, {"project", "source", "prune", "components"}, "")
    comps = body.get("components")
    if not isinstance(comps, list):
        issues.err("/components", "Invalid input: expected array")
        return issues
    if len(comps) > 5000:
        issues.err("/components", "Too big: expected array to have <=5000 items")
    for i, c in enumerate(comps):
        p = "/components/%d" % i
        if not isinstance(c, dict):
            issues.err(p, "Invalid input: expected object")
            continue
        issues.string(c.get("externalId"), p + "/externalId", 1, 500)
        issues.string(c.get("name"), p + "/name", 1, 200)
        if c.get("kind") not in COMPONENT_KINDS:
            issues.err(p + "/kind", "Invalid option")
        if "version" in c:
            issues.string(c["version"], p + "/version", 0, 100, nullable=True)
        keys = c.get("keys", [])
        if not isinstance(keys, list):
            issues.err(p + "/keys", "Invalid input: expected array")
        else:
            if len(keys) > 20:
                issues.err(p + "/keys", "Too big: expected array to have <=20 items")
            for j, k in enumerate(keys):
                check_key(k, "%s/keys/%d" % (p, j), issues)
        if "location" in c:
            issues.string(c["location"], p + "/location", 0, 500, nullable=True)
        if "tags" in c:
            tags = c["tags"]
            if not isinstance(tags, list):
                issues.err(p + "/tags", "Invalid input: expected array")
            else:
                if len(tags) > 20:
                    issues.err(p + "/tags", "Too big: expected array to have <=20 items")
                for j, t in enumerate(tags):
                    issues.string(t, "%s/tags/%d" % (p, j), 1, 50)
        if "eol" in c and c["eol"] is not None:
            e = c["eol"]
            if not isinstance(e, dict):
                issues.err(p + "/eol", "Invalid input: expected object")
            else:
                issues.string(e.get("product"), p + "/eol/product", 1, 100)
                issues.string(e.get("cycle"), p + "/eol/cycle", 1, 50)
        issues.extra(c, {"externalId", "name", "kind", "version", "keys", "location", "tags", "eol"}, p)
    return issues


def api_error(status, code, message, details=None):
    err = {"code": code, "message": message}
    if details is not None:
        err["details"] = details
    return status, {"error": err}, {}


def import_snapshot(body):
    """What the API does with a list, on the fields it compares: adds, updates, and removes what is gone."""
    key = (body["project"].strip().lower(), body["source"])
    snap = STATE["snapshots"].setdefault(key, {})
    result = {"importId": str(uuid.uuid4()), "projectId": str(uuid.uuid5(uuid.NAMESPACE_URL, key[0])), "status": "done",
              "created": 0, "updated": 0, "unchanged": 0, "removed": 0, "findingsOpened": 0, "findingsResolved": 0,
              "pending": 0}
    seen = set()
    for c in body["components"]:
        seen.add(c["externalId"])
        fields = {k: c.get(k) for k in ("name", "kind", "version", "keys", "location", "tags", "eol")}
        fields["version"] = (fields["version"] or "").strip() or None
        old = snap.get(c["externalId"])
        if old is None:
            result["created"] += 1
        elif old["removed"] or old["fields"] != fields:
            result["updated"] += 1
        else:
            result["unchanged"] += 1
        snap[c["externalId"]] = {"fields": fields, "removed": False}
    if body.get("prune"):
        for ext, old in snap.items():
            if ext not in seen and not old["removed"]:
                old["removed"] = True
                result["removed"] += 1
    return result


def allow_site(query):
    """The address that Allow sends the browser to, or None when the plugin's address is not a valid request."""
    q = dict(urllib.parse.parse_qsl(query))
    if set(q) != {"site", "back", "state", "challenge"}:
        return None
    site, back = urllib.parse.urlsplit(q["site"]), urllib.parse.urlsplit(q["back"])
    if site.scheme not in ("http", "https") or not site.netloc or (site.scheme, site.netloc) != (back.scheme, back.netloc):
        return None
    if not re.fullmatch(r"[\w-]{16,128}", q["state"], re.A) or not re.fullmatch(r"[\w-]{43}", q["challenge"], re.A):
        return None
    code = "vb_site_" + secrets.token_urlsafe(24)
    with LOCK:
        STATE["codes"][code] = {"site": q["site"], "challenge": q["challenge"]}
    answer = urllib.parse.parse_qsl(back.query) + [("versionbell_code", code), ("versionbell_state", q["state"])]
    return urllib.parse.urlunsplit(back._replace(query=urllib.parse.urlencode(answer)))


def exchange(raw, api_key):
    """The key for a code. The first try uses the code up, also when the verifier or the site is wrong."""
    try:
        body = json.loads(raw.decode("utf-8"))
    except (UnicodeDecodeError, ValueError):
        return api_error(400, "bad_request", "Body is not valid JSON")
    if not isinstance(body, dict) or set(body) != {"code", "verifier", "site"} or not all(isinstance(v, str) for v in body.values()):
        return api_error(400, "validation_error", "Some fields are not valid")
    with LOCK:
        kept = STATE["codes"].pop(body["code"], None)
    challenge = base64.urlsafe_b64encode(hashlib.sha256(body["verifier"].encode()).digest()).rstrip(b"=").decode()
    if kept is None or kept != {"site": body["site"], "challenge": challenge}:
        return api_error(403, "site_code_invalid", "The code is not valid")
    return 200, {"name": SYSTEM_NAME, "key": api_key}, {}


class Handler(BaseHTTPRequestHandler):
    server_version = "versionbell-mock/1"
    api_key = ""
    record_dir = None

    def log_message(self, fmt, *args):
        sys.stderr.write("%s %s\n" % (time.strftime("%H:%M:%S"), fmt % args))

    def send_json(self, status, obj, headers=None):
        data = json.dumps(obj).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(data)))
        for k, v in (headers or {}).items():
            self.send_header(k, str(v))
        self.end_headers()
        self.wfile.write(data)

    def read_body(self):
        n = int(self.headers.get("Content-Length") or 0)
        return self.rfile.read(n) if n > 0 else b""

    def do_GET(self):
        if self.path == "/healthz":
            return self.send_json(200, {"ok": True})
        if self.path.startswith("/connect/site?"):
            back = allow_site(self.path.split("?", 1)[1])
            if back is None:
                return self.send_json(400, {"error": {"code": "validation_error", "message": "not a valid request of a site"}})
            return self.send_json(302, {}, {"Location": back})
        if self.path == "/_mock/requests":
            with LOCK:
                summary = [{"n": r["n"], "time": r["time"], "path": r["path"], "status": r["response"]["status"],
                            "components": len((r.get("json") or {}).get("components") or [])
                            if isinstance(r.get("json"), dict) else None} for r in STATE["requests"]]
            return self.send_json(200, summary)
        m = re.fullmatch(r"/_mock/requests/(\d+)", self.path)
        if m:
            with LOCK:
                found = [r for r in STATE["requests"] if r["n"] == int(m.group(1))]
            return self.send_json(200, found[0]) if found else self.send_json(404, {"error": {"code": "not_found", "message": "no such request"}})
        return self.send_json(404, {"error": {"code": "not_found", "message": "Route not found"}})

    def do_POST(self):
        raw = self.read_body()
        if self.path == "/_mock/reset":
            with LOCK:
                STATE["requests"].clear()
                STATE["snapshots"].clear()
                STATE["queue"].clear()
                STATE["codes"].clear()
            return self.send_json(200, {"ok": True})
        if self.path == "/_mock/enqueue":
            try:
                entry = json.loads(raw.decode())
                assert isinstance(entry.get("status"), int)
            except (ValueError, AssertionError, AttributeError):
                return self.send_json(400, {"error": {"code": "bad_request", "message": "expected {status, body, headers}"}})
            with LOCK:
                STATE["queue"].append(entry)
            return self.send_json(200, {"queued": len(STATE["queue"])})
        if self.path == "/api/v1/site-connect/exchange":
            return self.send_json(*exchange(raw, self.api_key))
        if self.path != "/api/v1/inventory":
            return self.send_json(404, {"error": {"code": "not_found", "message": "Route not found"}})

        record = {"time": time.time(), "method": "POST", "path": self.path, "headers": dict(self.headers.items()),
                  "body_bytes": len(raw), "json": None, "validation": None}
        try:
            record["json"] = json.loads(raw.decode("utf-8"))
        except (UnicodeDecodeError, ValueError) as e:
            record["json_error"] = str(e)
        status, payload, headers = self.answer(raw, record)
        with LOCK:
            record["n"] = len(STATE["requests"]) + 1
            record["response"] = {"status": status, "headers": headers, "body": payload}
            STATE["requests"].append(record)
            if self.record_dir:
                with open(os.path.join(self.record_dir, "%03d.json" % record["n"]), "w", encoding="utf-8", newline="\n") as f:
                    json.dump(record, f, indent=2, ensure_ascii=False)
        self.send_json(status, payload, headers)

    def answer(self, raw, record):
        issues = validate(record["json"]) if record["json"] is not None else None
        if issues:
            record["validation"] = {"ok": not issues.errors, "errors": issues.errors, "notes": issues.notes}
        with LOCK:
            forced = STATE["queue"].pop(0) if STATE["queue"] else None
        if forced:
            record["forced"] = True
            return forced["status"], forced.get("body", {}), forced.get("headers", {})
        auth = self.headers.get("Authorization") or ""
        if not auth.startswith("Bearer "):
            return api_error(401, "unauthorized", "Authentication required")
        if auth[7:].strip() != self.api_key:
            return api_error(401, "unauthorized", "Invalid or revoked API key")
        ctype = (self.headers.get("Content-Type") or "").split(";")[0].strip().lower()
        if ctype != "application/json":
            return api_error(415, "unsupported_media_type", "Unsupported Media Type: %s" % ctype)
        if record["json"] is None:
            return api_error(400, "bad_request", "Body is not valid JSON")
        if issues.errors:
            return api_error(400, "validation_error", "Some fields are not valid", issues.errors)
        ids = [c["externalId"] for c in record["json"]["components"]]
        dup = next((i for i in ids if ids.count(i) > 1), None)
        if dup:
            return api_error(400, "bad_request", 'Duplicate externalId "%s"' % dup)
        with LOCK:
            return 200, import_snapshot(record["json"]), {}


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--port", type=int, default=8080)
    ap.add_argument("--record-dir")
    a = ap.parse_args()
    Handler.api_key = os.environ.get("MOCK_API_KEY", "")
    if not Handler.api_key:
        sys.exit("MOCK_API_KEY is not set")
    if a.record_dir:
        os.makedirs(a.record_dir, exist_ok=True)
        Handler.record_dir = a.record_dir
    server = ThreadingHTTPServer(("0.0.0.0", a.port), Handler)
    server.daemon_threads = True
    sys.stderr.write("mock inventory API on :%d\n" % a.port)
    server.serve_forever()


if __name__ == "__main__":
    main()
