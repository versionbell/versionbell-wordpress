#!/usr/bin/env python3
"""End-to-end test of the WordPress reporter plugin, with Docker. Standard library only.

    python3 -I tests/e2e.py [--keep] [--no-multisite] [--record]

Run it where `docker` works. Images come from mirror.gcr.io (MariaDB 11, WordPress on PHP 8.3 with Apache, Python 3.12
for the mock); WP-CLI is downloaded from GitHub, plugins and themes from wordpress.org. It creates exactly these objects
and removes them at the end, by name (--keep leaves them for inspection):
    network    vb-e2e-net
    volumes    vb-e2e-dbdata, vb-e2e-wphtml
    containers vb-e2e-db, vb-e2e-mock (mock_api.py), vb-e2e-wp
With --record it writes the first inventory the plugin sent to tests/sample-payload.json. Passwords and the API key are
random and never printed.

What it checks, in order: activation from the zip (daily event, first report ~5 minutes later), the payload against the
rules of the API and against what WP-CLI lists, headers; the debounce (one pending report however many changes) and a
real WP-Cron run; 402, 429 (Retry-After), 500 and the failure notice (admins only, dismissible); the settings page
(constants lock the fields, the key is never shown, Send now, wrong key, invalid URL, capability and nonces); the
must-use install; uninstall; a multisite network.
"""
import argparse
import json
import os
import re
import secrets
import subprocess
import sys
import tempfile
import time
import traceback
import urllib.request
import zipfile

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.dirname(HERE)
PLUGIN_DIR = os.path.join(ROOT, "versionbell-reporter")
SLUG = "versionbell-reporter"
VERSION = re.search(r"define\( 'VERSIONBELL_REPORTER_VERSION', '([^']+)' \)", open(os.path.join(PLUGIN_DIR, SLUG + ".php"), encoding="utf-8").read()).group(1)

NET = "vb-e2e-net"
VOL_DB, VOL_WP = "vb-e2e-dbdata", "vb-e2e-wphtml"
DB, MOCK, WP = "vb-e2e-db", "vb-e2e-mock", "vb-e2e-wp"
IMG_DB = "mirror.gcr.io/library/mariadb:11"
IMG_PY = "mirror.gcr.io/library/python:3.12-alpine"
IMG_WP = "mirror.gcr.io/library/wordpress:php8.3-apache"
WPCLI_URL = "https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar"
SITE = "http://" + WP
SITE2 = SITE + "/site2/"
PROJECT = WP
MOCK_URL = "http://%s:8080" % MOCK  # for WordPress
MOCK_HERE = ""  # for this script: a port of 127.0.0.1, which setup() learns
SEND, DAILY = "versionbell_reporter_send", "versionbell_reporter_daily"

API_KEY = "vb_" + secrets.token_urlsafe(32)
WRONG_KEY = "vb_" + secrets.token_urlsafe(32)
DB_PASS, DB_ROOT_PASS = secrets.token_urlsafe(18), secrets.token_urlsafe(18)
ADMIN_PASS, EDITOR_PASS = secrets.token_urlsafe(18), secrets.token_urlsafe(18)
SECRETS = [API_KEY, WRONG_KEY, DB_PASS, DB_ROOT_PASS, ADMIN_PASS, EDITOR_PASS]

RESULTS = []
TMP = None


def redact(text):
    text = str(text)
    for s in SECRETS:
        text = text.replace(s, "***")
    return text


def log(msg=""):
    print(redact(msg), flush=True)


def check(name, ok, detail=""):
    RESULTS.append((name, bool(ok)))
    log(("  ok    " if ok else "  FAIL  ") + name + ("" if ok or detail == "" else "  -> " + json.dumps(detail, default=str)[:900]))
    return bool(ok)


def run(cmd, input=None, ok=True, timeout=180):
    p = subprocess.run(cmd, input=input, capture_output=True, text=True, timeout=timeout)
    if ok and p.returncode != 0:
        raise RuntimeError(redact("%s -> exit %d: %s" % (" ".join(cmd[:3] + cmd[-4:]), p.returncode, (p.stderr or p.stdout)[-1500:])))
    return p


def docker(*args, **kw):
    return run(["docker", *args], **kw)


def wp_cmd(args, root=False, url=None):
    cmd = ["docker", "exec", "-u", "root" if root else "www-data", "-e", "HOME=/tmp", "-e", "WP_CLI_CACHE_DIR=/tmp/wp-cli-cache",
           "-w", "/var/www/html", WP, "wp", *args]
    if root:
        cmd.append("--allow-root")
    if url:
        cmd.append("--url=" + url)
    return cmd


def wp(*args, root=False, url=None):
    return run(wp_cmd(args, root, url)).stdout.strip()


def wp_rc(*args, root=False, url=None):
    return run(wp_cmd(args, root, url), ok=False)


def wp_json(*args, url=None):
    return json.loads(wp(*args, "--format=json", url=url) or "null")


def option(name, url=None):
    p = wp_rc("option", "get", name, "--format=json", url=url)
    return json.loads(p.stdout) if p.returncode == 0 else None


def state():
    return option("versionbell_reporter_state") or {}


def put_file(path, content, user="www-data"):
    run(["docker", "exec", "-i", "-u", user, WP, "sh", "-c", 'mkdir -p "$(dirname "$0")" && cat > "$0"', path], input=content)


def sh(script, user="www-data"):
    return run(["docker", "exec", "-u", user, WP, "sh", "-c", script]).stdout.strip()


def cron(url=None):
    """Our scheduled events: [{hook, time, schedule}]."""
    return [e for e in wp_json("cron", "event", "list", "--fields=hook,time,schedule", url=url) if e["hook"].startswith("versionbell_reporter_")]


def sends(url=None):
    return [e for e in cron(url) if e["hook"] == SEND]


def run_send_now():
    """Schedules our single event for now and runs it, as WP-Cron would."""
    wp_rc("cron", "event", "delete", SEND)
    wp("cron", "event", "schedule", SEND, "now")
    wp("cron", "event", "run", SEND)


def mock(method, path, body=None):
    """Asks the mock directly. With a "docker exec" for each question, one in some hundreds never came back."""
    data = json.dumps(body).encode() if body is not None else None
    question = urllib.request.Request(MOCK_HERE + path, data=data, method=method, headers={"Content-Type": "application/json"})
    with urllib.request.build_opener(urllib.request.ProxyHandler({})).open(question, timeout=30) as answer:
        return json.loads(answer.read().decode())


def requests_seen():
    return len(mock("GET", "/_mock/requests"))


def wait_request(n, timeout=60):
    end = time.time() + timeout
    while time.time() < end:
        if requests_seen() >= n:
            return mock("GET", "/_mock/requests/%d" % n)
        time.sleep(1)
    raise RuntimeError("the mock did not receive request %d" % n)


def last_request():
    return mock("GET", "/_mock/requests/%d" % requests_seen())


def enqueue(status, body, headers=None):
    mock("POST", "/_mock/enqueue", {"status": status, "body": body, "headers": headers or {}})


def admin(action, user="admin", network=False, url=None, key=None, forget=False, secret=API_KEY):
    env = {"WP_PASS": ADMIN_PASS if user == "admin" else EDITOR_PASS, "WP_SECRET": secret, "WP_KEY": key or ""}
    cmd = ["docker", "exec"]
    for k, v in env.items():
        cmd += ["-e", "%s=%s" % (k, v)]
    cmd += [MOCK, "python3", "-I", "/tests/admin_flow.py", action, "--base", SITE, "--user", user, "--secret-env", "WP_SECRET"]
    if network:
        cmd.append("--network")
    if url is not None:
        cmd += ["--url", url]
    if key is not None:
        cmd += ["--key-env", "WP_KEY"]
    if forget:
        cmd.append("--forget")
    return json.loads(run(cmd).stdout)


def notices_text(page):
    return " | ".join(n["text"] for n in page.get("notices") or [])


def first_word(v):
    m = re.match(r"[^\s*]+", v or "")
    return m.group(0) if m else None


def expected_inventory(urls=(None,)):
    """What the plugin must send, from WP-CLI and PHP: {externalId: fields}. urls: the sites of a network."""
    home = SITE
    base = PROJECT + "/wp/site"
    core = wp("core", "version")
    exp = {base + "/core": {"name": "WordPress", "kind": "wordpress", "version": core, "location": home,
                            "keys": [{"kind": "wordpress", "ecosystem": "wordpress-core", "package": "wordpress"}],
                            "tags": ["wordpress"], "eol": {"product": "wordpress", "cycle": ".".join(core.split(".")[:2])}}}
    plugins, themes = {}, {}
    for url in urls:
        for p in wp_json("plugin", "list", "--fields=name,status,version,title", url=url):
            if p["status"] == "dropin":
                continue
            mu = p["status"] == "must-use"  # a must-use copy and a regular plugin can share a slug
            e = plugins.setdefault((p["name"], mu), {"title": p["title"], "version": p["version"], "mu": mu, "active": False})
            e["active"] = e["active"] or p["status"] in ("active", "active-network")
        for t in wp_json("theme", "list", "--fields=name,status,version,title", url=url):
            e = themes.setdefault(t["name"], {"title": t["title"], "version": t["version"], "active": False})
            e["active"] = e["active"] or t["status"] in ("active", "parent")
    for (slug, _mu), p in plugins.items():
        tags = ["wordpress", "wp-plugin"] + (["mu-plugin"] if p["mu"] else ([] if p["active"] else ["inactive"]))
        exp["%s/%s/%s" % (base, "mu-plugin" if p["mu"] else "plugin", slug)] = {
            "name": p["title"], "kind": "wordpress", "version": first_word(p["version"]), "location": home,
            "keys": [{"kind": "wordpress", "ecosystem": "wordpress-plugin", "package": slug.lower()}], "tags": tags}
    paged = {d.rsplit("/", 2)[-2] for d in sh("find /var/www/html/wp-content/themes -mindepth 2 -maxdepth 2 -type d -name 'page-*'").splitlines()}
    for slug, t in themes.items():
        exp["%s/theme/%s" % (base, slug)] = {
            "name": t["title"], "kind": "wordpress", "version": first_word(t["version"]), "location": home,
            "keys": [{"kind": "wordpress", "ecosystem": "wordpress-theme", "package": slug.lower()}],
            "tags": ["wordpress", "wp-theme"] + (["page-folder"] if slug in paged else []) + ([] if t["active"] else ["inactive"])}
    php = re.match(r"\d+\.\d+\.\d+", run(["docker", "exec", WP, "php", "-r", "echo PHP_VERSION;"]).stdout).group(0)
    exp[PROJECT + "/runtime/php"] = {"name": "PHP", "kind": "product", "version": php, "location": home, "tags": ["runtime"],
                                     "keys": [{"kind": "product", "vendor": "php", "product": "php"}],
                                     "eol": {"product": "php", "cycle": ".".join(php.split(".")[:2])}}
    server = wp("eval", "global $wpdb; echo $wpdb->get_var('SELECT VERSION()');")
    db = re.match(r"\d+\.\d+\.\d+", server).group(0)
    maria = "mariadb" in server.lower()
    exp[PROJECT + "/runtime/db"] = {"name": "MariaDB" if maria else "MySQL", "kind": "product", "version": db, "location": home,
                                    "tags": ["runtime"], "eol": {"product": "mariadb" if maria else "mysql", "cycle": ".".join(db.split(".")[:2])},
                                    "keys": [{"kind": "product", "vendor": "mariadb", "product": "mariadb"} if maria else
                                             {"kind": "product", "vendor": "oracle", "product": "mysql"}]}
    return exp


def check_inventory(label, rec, exp):
    body = rec.get("json") or {}
    v = rec.get("validation") or {}
    check(label + ": a list the service would take (mock_api.py)", v.get("ok") is True, v)
    check(label + ": no field the API would drop", not v.get("notes"), v.get("notes"))
    check(label + ": project, source, prune", [body.get("project"), body.get("source"), body.get("prune")] == [PROJECT, "wp-plugin", True],
          [body.get("project"), body.get("source"), body.get("prune")])
    got = {c["externalId"]: c for c in body.get("components") or []}
    check(label + ": the components WP-CLI lists, and only those (%d)" % len(exp), set(got) == set(exp),
          {"missing": sorted(set(exp) - set(got)), "extra": sorted(set(got) - set(exp))})
    diffs = {}
    for ext, want in exp.items():
        c = got.get(ext)
        if c is None:
            continue
        d = {k: [c.get(k), w] for k, w in want.items() if c.get(k) != w}
        extra = sorted(set(c) - set(want) - {"externalId"})
        if extra:
            d["unexpected fields"] = extra
        if d:
            diffs[ext] = d
    check(label + ": names, versions, keys, tags, location, eol of every component", not diffs, diffs)
    return got


def header(rec, name):
    return next((v for k, v in rec["headers"].items() if k.lower() == name.lower()), None)


def check_headers(label, rec, key, core):
    h = {k.lower(): v for k, v in rec["headers"].items()}
    check(label + ": Authorization: Bearer <key>", h.get("authorization") == "Bearer " + key, h.get("authorization"))
    check(label + ": Content-Type JSON", (h.get("content-type") or "").startswith("application/json"), h.get("content-type"))
    ua = "%s-reporter/%s; WordPress/%s" % ("versionbell", VERSION, core)
    check(label + ": User-Agent " + ua, h.get("user-agent") == ua, h.get("user-agent"))


def near(t, want, slack):
    return t is not None and abs(int(t) - int(want)) <= slack


def build_zip(tmp):
    path = os.path.join(tmp, SLUG + ".zip")
    with zipfile.ZipFile(path, "w", zipfile.ZIP_DEFLATED) as z:
        for dirpath, _dirs, files in os.walk(PLUGIN_DIR):
            for f in sorted(files):
                full = os.path.join(dirpath, f)
                z.write(full, os.path.join(SLUG, os.path.relpath(full, PLUGIN_DIR)).replace(os.sep, "/"))
    return path


def settle():
    """Apache's PHP caches compiled files and checks them for changes every 2 s (opcache.revalidate_freq in the image):
    wait that long after editing wp-config.php, before the next HTTP request."""
    time.sleep(3)


def make_zip(name, files):
    """A plugin zip in the temporary directory, copied into the WordPress container's /tmp. files: {path: content}."""
    path = os.path.join(TMP, name)
    with zipfile.ZipFile(path, "w", zipfile.ZIP_DEFLATED) as z:
        for arc, content in files.items():
            z.writestr(arc, content)
    docker("cp", path, WP + ":/tmp/" + name)
    return "/tmp/" + name


def extra_plugin(version):
    return {"vb-e2e-extra/vb-e2e-extra.php": "<?php\n/**\n * Plugin Name: VersionBell E2E Extra\n * Version: %s\n */\n" % version}


def remove_all():
    for c in (WP, MOCK, DB):
        docker("rm", "-f", "-v", c, ok=False)
    docker("network", "rm", NET, ok=False)
    for v in (VOL_DB, VOL_WP):
        docker("volume", "rm", v, ok=False)


# ---------------------------------------------------------------------------------------------------------------------
def setup(zip_path):
    global MOCK_HERE
    log("== setup")
    remove_all()  # leftovers of an interrupted run: the same names, nothing else
    docker("network", "create", NET)
    docker("volume", "create", VOL_DB)
    docker("volume", "create", VOL_WP)
    docker("run", "-d", "--name", DB, "--network", NET, "-v", VOL_DB + ":/var/lib/mysql",
           "-e", "MARIADB_ROOT_PASSWORD=" + DB_ROOT_PASS, "-e", "MARIADB_DATABASE=wordpress",
           "-e", "MARIADB_USER=wordpress", "-e", "MARIADB_PASSWORD=" + DB_PASS, IMG_DB, timeout=600)  # with the download of the image
    docker("run", "-d", "--name", MOCK, "--network", NET, "-p", "127.0.0.1::8080", "-v", HERE + ":/tests:ro", "-e", "MOCK_API_KEY=" + API_KEY,
           IMG_PY, "python3", "-I", "/tests/mock_api.py", "--port", "8080", "--record-dir", "/rec", timeout=600)
    MOCK_HERE = "http://" + docker("port", MOCK, "8080/tcp").stdout.split()[0]
    end = time.time() + 180
    while run(["docker", "exec", "-e", "MYSQL_PWD=" + DB_PASS, DB, "mariadb", "-h", "127.0.0.1", "-u", "wordpress", "-e", "SELECT 1", "wordpress"], ok=False).returncode:
        if time.time() > end:
            raise RuntimeError("MariaDB did not start")
        time.sleep(2)
    extra = "define('DISABLE_WP_CRON', true); define('WP_DEBUG_LOG', true); define('WP_DEBUG_DISPLAY', false);"
    docker("run", "-d", "--name", WP, "--network", NET, "-v", VOL_WP + ":/var/www/html", "-e", "WORDPRESS_DB_HOST=" + DB,
           "-e", "WORDPRESS_DB_USER=wordpress", "-e", "WORDPRESS_DB_PASSWORD=" + DB_PASS, "-e", "WORDPRESS_DB_NAME=wordpress",
           "-e", "WORDPRESS_DEBUG=1", "-e", "WORDPRESS_CONFIG_EXTRA=" + extra, IMG_WP, timeout=600)
    end = time.time() + 180
    while run(["docker", "exec", WP, "sh", "-c", "test -f /var/www/html/wp-config.php && curl -s -o /dev/null http://localhost/"], ok=False).returncode:
        if time.time() > end:
            raise RuntimeError("WordPress did not start")
        time.sleep(2)
    docker("exec", WP, "curl", "-fsSL", "--retry", "3", "-o", "/usr/local/bin/wp", WPCLI_URL)
    docker("exec", WP, "chmod", "+x", "/usr/local/bin/wp")
    log("  WP-CLI " + wp("cli", "version"))
    wp("core", "install", "--url=" + SITE, "--title=VersionBell E2E", "--admin_user=admin", "--admin_password=" + ADMIN_PASS,
       "--admin_email=admin@example.org", "--skip-email")
    wp("user", "create", "editor", "editor@example.org", "--role=editor", "--user_pass=" + EDITOR_PASS)
    sh("touch wp-content/debug.log")
    wp("plugin", "install", "classic-editor", "--activate")
    wp("plugin", "install", "query-monitor")
    wp("theme", "install", "twentytwelve")
    if wp_rc("theme", "is-installed", "twentytwentyfour").returncode:
        wp("theme", "install", "twentytwentyfour")
    put_file("/var/www/html/wp-content/themes/vb-child/style.css", "/*\nTheme Name: VersionBell Child\nTemplate: twentytwentyfour\nVersion: 1.0.0\n*/\n")
    wp("theme", "activate", "vb-child")
    put_file("/var/www/html/wp-content/mu-plugins/vb-e2e-sample.php", "<?php\n/**\n * Plugin Name: VersionBell E2E Sample MU\n * Version: 1.2.3\n */\n")
    put_file("/var/www/html/wp-content/db-error.php", "<?php\n// A drop-in (used only when the database is down): must not be reported.\n")
    docker("cp", zip_path, WP + ":/tmp/" + SLUG + ".zip")
    log("  WordPress %s, PHP %s, %s" % (wp("core", "version"), run(["docker", "exec", WP, "php", "-r", "echo PHP_VERSION;"]).stdout,
                                       wp("eval", "global $wpdb; echo $wpdb->db_server_info();")))


def phase_activation(record):
    log("== activation from the zip, configured by wp-config.php constants")
    wp("config", "set", "VERSIONBELL_URL", MOCK_URL, "--type=constant", root=True)
    wp("config", "set", "VERSIONBELL_API_KEY", API_KEY, "--type=constant", root=True)
    t = time.time()
    wp("plugin", "install", "/tmp/%s.zip" % SLUG, "--activate")
    ev = cron()
    daily = [e for e in ev if e["hook"] == DAILY]
    check("activation schedules the daily report", len(daily) == 1 and daily[0]["schedule"] == "daily" and t < daily[0]["time"] <= t + 86400 + 60, ev)
    s = [e for e in ev if e["hook"] == SEND]
    check("activation schedules one first report ~5 minutes later", len(s) == 1 and near(s[0]["time"], t + 300, 20), ev)
    check("nothing sent before the event runs", requests_seen() == 0)
    wp("cron", "event", "run", SEND)
    rec = wait_request(1)
    core = wp("core", "version")
    exp = expected_inventory()
    check_headers("report 1", rec, API_KEY, core)
    got = check_inventory("report 1", rec, exp)
    check("report 1: the drop-in is not reported", not any("db-error" in k for k in got))
    check("report 1: the mock answered 200 with InventoryResult", rec["response"]["status"] == 200 and rec["response"]["body"].get("created") == len(exp), rec["response"])
    if record:
        with open(os.path.join(HERE, "sample-payload.json"), "w", encoding="utf-8", newline="\n") as f:
            json.dump(rec["json"], f, indent=2, ensure_ascii=False)
            f.write("\n")
    st = state()
    check("state: last success recorded, no failures", st.get("last_success", 0) >= int(t) and st.get("failures") == 0 and st["last_result"]["created"] == len(exp), st)
    check("no pending report after it ran", not sends())


def phase_debounce():
    log("== debounce: changes schedule one report, ~5 minutes later")
    t = time.time()
    wp("plugin", "activate", "query-monitor")
    s = sends()
    check("activating a plugin schedules one report ~300 s later", len(s) == 1 and near(s[0]["time"], t + 300, 20), s)
    first = s[0]["time"] if s else None
    wp("plugin", "deactivate", "classic-editor")
    wp("theme", "activate", "twentytwelve")
    wp("theme", "activate", "vb-child")
    wp("plugin", "delete", "akismet")
    s = sends()
    check("more changes (deactivation, theme switches, deletion): still one report, not postponed", len(s) == 1 and s[0]["time"] == first, s)
    check("still nothing sent", requests_seen() == 1)

    log("== installs, updates and core updates schedule a report too")
    wp_rc("cron", "event", "delete", SEND)
    wp("plugin", "install", make_zip("vb-e2e-extra-1.0.0.zip", extra_plugin("1.0.0")))
    check("installing a plugin (upgrader_process_complete) schedules a report", len(sends()) == 1, sends())
    wp_rc("cron", "event", "delete", SEND)
    wp("plugin", "install", make_zip("vb-e2e-extra-1.1.0.zip", extra_plugin("1.1.0")), "--force")
    check("replacing it with a new version schedules a report", len(sends()) == 1, sends())
    wp_rc("cron", "event", "delete", SEND)
    # What update_core() fires at the end; its other callback lives in update-core.php, loaded during real updates.
    wp("eval", "require_once ABSPATH . 'wp-admin/includes/update-core.php'; do_action( '_core_updated_successfully', $GLOBALS['wp_version'] );")
    check("a core update (_core_updated_successfully, simulated) schedules a report", len(sends()) == 1, sends())

    log("== a real WP-Cron run (wp-cron.php over HTTP), with the delay filtered down to 2 s")
    put_file("/var/www/html/wp-content/mu-plugins/vb-e2e-fast.php",
             "<?php\n/**\n * Plugin Name: VersionBell E2E fast debounce\n * Version: 1.0.0\n */\n"
             "add_filter( 'versionbell_reporter_debounce_delay', function () { return 2; } );\n")
    wp_rc("cron", "event", "delete", SEND)
    wp("plugin", "activate", "classic-editor")
    s = sends()
    check("the debounce delay filter is applied", len(s) == 1 and s[0]["time"] <= time.time() + 3, s)
    time.sleep(4)
    n = requests_seen()
    code = docker("exec", WP, "curl", "-s", "-o", "/dev/null", "-w", "%{http_code}", SITE + "/wp-cron.php").stdout
    check("wp-cron.php answered", code == "200", code)
    rec = wait_request(n + 1)
    got = check_inventory("report after WP-Cron", rec, expected_inventory())
    check("query-monitor is no longer inactive", "inactive" not in got.get(PROJECT + "/wp/site/plugin/query-monitor", {}).get("tags", ["inactive"]))
    body = rec["response"]["body"]
    check("the deleted plugin is pruned (removed 1), the new mu-plugin and plugin created (2)", body.get("removed") == 1 and body.get("created") == 2, body)
    extra = got.get(PROJECT + "/wp/site/plugin/vb-e2e-extra") or {}
    check("the updated plugin is reported with its new version", extra.get("version") == "1.1.0", extra)
    check("the event was consumed", not sends())


def phase_errors():
    log("== errors: 402, 429 with Retry-After, 500, the failure notice")
    n = requests_seen()
    enqueue(402, {"error": {"code": "plan_limit", "message": "Your plan allows 25 components. Remove some or upgrade."}})
    run_send_now()
    st = state()
    err = st.get("last_error") or {}
    check("402 recorded: status, code, message", [err.get("status"), err.get("code"), err.get("detail")] == [402, "plan_limit", "Your plan allows 25 components. Remove some or upgrade."], err)
    check("402 counts as failure 1", st.get("failures") == 1, st.get("failures"))
    check("402: no automatic retry (a person must act)", not sends(), cron())
    check("402: the request carried a valid inventory", wait_request(n + 1).get("validation", {}).get("ok") is True)

    t = time.time()
    enqueue(429, {"error": {"code": "rate_limited", "message": "Rate limit exceeded, retry in 2 minutes"}},
            {"Retry-After": "120", "x-ratelimit-limit": "60", "x-ratelimit-remaining": "0"})
    run_send_now()
    st = state()
    err = st.get("last_error") or {}
    s = sends()
    check("429 recorded, failure 2", err.get("status") == 429 and st.get("failures") == 2, [err, st.get("failures")])
    check("429: retry scheduled at Retry-After (120 s)", len(s) == 1 and near(s[0]["time"], t + 120, 15) and near(err.get("retry_at"), t + 120, 15), [s, err.get("retry_at")])
    retry_at = s[0]["time"] if s else None
    wp("plugin", "deactivate", "query-monitor")
    s = sends()
    check("429: a change does not bring the report before Retry-After", len(s) == 1 and s[0]["time"] == retry_at, s)
    n = requests_seen()
    wp("cron", "event", "run", DAILY)
    check("429: the daily report waits for the retry instead of sending", requests_seen() == n and [e["time"] for e in sends()] == [retry_at], sends())

    t = time.time()
    enqueue(500, {"error": {"code": "internal", "message": "Something went wrong on our side"}})
    wp("cron", "event", "run", SEND)
    st = state()
    s = sends()
    check("500 recorded, failure 3", (st.get("last_error") or {}).get("status") == 500 and st.get("failures") == 3, st.get("last_error"))
    check("500: retry with back-off (6 h at the third failure)", len(s) == 1 and near(s[0]["time"], t + 6 * 3600, 30), s)

    d = admin("dashboard")
    text = " ".join(x["text"] for x in d["ours"])
    check("notice for administrators after 3 failures", len(d["ours"]) == 1 and "The last 3 reports failed" in text and "Something went wrong on our side" in text, d)
    check("the notice is dismissible", d["ours"] and "is-dismissible" in d["ours"][0]["class"] and d["nonce"], d["ours"])
    d = admin("dashboard", user="editor")
    check("no notice for an editor", d["status"] == 200 and not d["ours"], d)
    d = admin("dismiss")
    check("dismissing it (AJAX) hides it for this user", d["before"] and d.get("ajax", {}).get("status") == 200 and '"success":true' in d["ajax"]["body"] and not d["after"], d)
    meta = wp_rc("user", "meta", "get", "admin", "versionbell_reporter_dismissed").stdout.strip()
    check("the dismissal is tied to this run of failures", meta == str(state().get("streak_started")), [meta, state().get("streak_started")])

    p = admin("page")
    check("settings page (constants): both fields locked, no Save button", p["url_field"]["disabled"] and p["key_field"]["disabled"] and not p["save_button"], [p["url_field"], p["key_field"], p["save_button"]])
    check("settings page: the key is never in the page, only its last 4 characters", not p["secret_leak"] and API_KEY[-4:] in (p["key_field"]["placeholder"] or ""), p["key_field"])
    check("settings page: shows the last error with its HTTP status", "HTTP 500" in p["rows"].get("Last error", ""), p["rows"].get("Last error"))
    check("settings page: shows the data that will be sent", isinstance(p["preview"], dict) and p["preview"].get("project") == PROJECT)
    n = requests_seen()
    p = admin("send")
    check("Send now: success with the numbers", "Inventory sent:" in notices_text(p) and "findings opened" in notices_text(p), p["notices"])
    check("Send now: one request", requests_seen() == n + 1)
    st = state()
    check("success resets the failures and the 429 wait", st.get("failures") == 0 and st.get("not_before") == 0, st)
    check("success drops the pending retry of the last failure", not sends(), sends())
    d = admin("dashboard")
    check("the notice is gone after a success", not d["ours"], d["ours"])
    enqueue(402, {"error": {"code": "plan_limit", "message": "Your plan allows 25 components. Remove some or upgrade."}})
    p = admin("send")
    check("Send now failing: error with HTTP status and message", "Sending failed (HTTP 402)." in notices_text(p) and "Plan limit reached" in notices_text(p), p["notices"])
    check("a failed Send now does not count toward the notice", state().get("failures") == 0, state().get("failures"))


def phase_settings():
    log("== settings page without constants")
    wp("config", "delete", "VERSIONBELL_URL", "--type=constant", root=True)
    wp("config", "delete", "VERSIONBELL_API_KEY", "--type=constant", root=True)
    settle()
    p = admin("page")
    check("fields unlocked, the URL shows the hosted service", not p["url_field"]["disabled"] and not p["key_field"]["disabled"] and p["url_field"]["value"] == "https://versionbell.com", [p["url_field"], p["key_field"]])
    check("without a key: Connect can be pressed, no status yet", p["connect_button"] == {"value": "Connect", "disabled": False} and p["connected"] is None and "Reporting" not in p["rows"],
          [p["connect_button"], p["connected"], p["rows"].get("Reporting")])
    t = time.time()
    p = admin("save", url=MOCK_URL + "/api/v1/", key=WRONG_KEY, secret=WRONG_KEY)
    check("save: URL normalized (API path dropped), key saved", "Settings saved." in notices_text(p) and p["url_field"]["value"] == MOCK_URL and WRONG_KEY[-4:] in (p["key_field"]["placeholder"] or ""), [p["notices"], p["url_field"], p["key_field"]])
    check("save: the key is not in the page", not p["secret_leak"])
    check("save: http:// warning shown", "http://" in p["rows"].get("Reporting", ""), p["rows"].get("Reporting"))
    s = sends()
    check("save: a report is scheduled soon", len(s) == 1 and s[0]["time"] <= t + 30, s)
    stored = option("versionbell_reporter_settings") or {}
    check("the key is stored encrypted, not as typed", str(stored.get("api_key", "")).startswith("enc1:") and WRONG_KEY not in json.dumps(stored) and stored.get("url") == MOCK_URL, {k: (v if k != "api_key" else v[:5]) for k, v in stored.items()})
    p = admin("send", secret=WRONG_KEY)
    check("Send now with a wrong key: HTTP 401 and the reason", "Sending failed (HTTP 401)." in notices_text(p) and "API key was refused" in notices_text(p), p["notices"])
    check("the request carried the key typed in the form", header(last_request(), "Authorization") == "Bearer " + WRONG_KEY)
    p = admin("save", url=MOCK_URL, key="Bearer " + API_KEY)
    p = admin("send")
    check("a key pasted as \"Bearer <key>\" is saved as the key; Send now succeeds", "Inventory sent:" in notices_text(p) and header(last_request(), "Authorization") == "Bearer " + API_KEY, p["notices"])
    check("the new key is not in the page", not p["secret_leak"])
    p = admin("save", url="ftp://example.org", key=WRONG_KEY, secret=WRONG_KEY)
    check("an ftp:// URL is refused and nothing is saved, not even the key typed with it",
          "must start with https://" in notices_text(p) and "Nothing was saved." in notices_text(p) and "Settings saved." not in notices_text(p)
          and p["url_field"]["value"] == MOCK_URL and API_KEY[-4:] in (p["key_field"]["placeholder"] or "") and not p["secret_leak"], [p["notices"], p["url_field"]])
    p = admin("save", url="https://user:pw@example.org")
    check("a URL with credentials is refused", "must not contain a user name or password" in notices_text(p) and p["url_field"]["value"] == MOCK_URL, p["notices"])
    p = admin("save", forget=True)
    check("Remove the saved key: the page offers Connect again", (p["connect_button"] or {}).get("value") == "Connect" and (option("versionbell_reporter_settings") or {}).get("api_key") == "", p["connect_button"])
    n = requests_seen()
    p = admin("connect")
    check("Connect asks the service with site, back, state and challenge", p["asked"] == ["back", "challenge", "site", "state"] and p["answered"], [p["asked"], p["answered"]])
    check("Connect: the first list is sent at once with the new key", "Connected. The first list has been sent." in notices_text(p) and requests_seen() == n + 1
          and header(last_request(), "Authorization") == "Bearer " + API_KEY, p["notices"])
    check("Connect: the name of the system is shown as text", p["connected"] == "Connected as Shop <b>& Co</b>." and (p["connect_button"] or {}).get("value") == "Connect again", [p["connected"], p["connect_button"]])
    stored = option("versionbell_reporter_settings") or {}
    check("Connect: the key is stored encrypted and is not in the page", str(stored.get("api_key", "")).startswith("enc1:") and API_KEY not in json.dumps(stored) and not p["secret_leak"])
    check("the same answer a second time is refused, and the key stays", "This answer does not belong to your request." in notices_text(p["again"])
          and (option("versionbell_reporter_settings") or {}).get("api_key") == stored.get("api_key"), p["again"]["notices"])
    p = admin("save", key=API_KEY)
    check("a key typed by hand: connected, without a name", p["connected"] == "Connected.", p["connected"])
    d = admin("denied", user="editor")
    check("an editor gets 403 from the page and all forms", [d["page"], d["save"], d["send"], d["connect"]] == [403, 403, 403, 403], d)
    d = admin("nononce")
    check("an administrator without the nonce gets 403 from all forms", [d["save"], d["send"], d["connect"]] == [403, 403, 403], d)
    check("nothing was changed by those posts", (option("versionbell_reporter_settings") or {}).get("url") == MOCK_URL)


def phase_mu():
    log("== must-use install (no activation hook)")
    wp("plugin", "deactivate", SLUG)
    check("deactivation removes both schedules", not cron(), cron())
    sh("cp wp-content/plugins/%s/%s.php wp-content/mu-plugins/%s.php" % (SLUG, SLUG, SLUG))
    wp("option", "delete", "versionbell_reporter_state")
    ev = cron()
    check("as a must-use plugin: daily report and first report scheduled on their own", sorted(e["hook"] for e in ev) == [DAILY, SEND], ev)
    p = admin("page")
    check("the settings page says must-use", "Must-use plugin" in p["rows"].get("Installed as", ""), p["rows"].get("Installed as"))
    n = requests_seen()
    wp("cron", "event", "run", SEND)
    rec = wait_request(n + 1)
    got = check_inventory("report from the must-use copy", rec, expected_inventory())
    mu = got.get(PROJECT + "/wp/site/mu-plugin/" + SLUG) or {}
    check("it reports itself as mu-plugin %s" % VERSION, mu.get("version") == VERSION and "mu-plugin" in mu.get("tags", []), mu)
    wp("plugin", "activate", SLUG)
    code = docker("exec", WP, "curl", "-s", "-o", "/dev/null", "-w", "%{http_code}", SITE + "/").stdout
    check("both copies present and the regular one active: no fatal error, the site answers", code == "200" and wp("eval", "echo VERSIONBELL_REPORTER_VERSION;") == VERSION, code)
    wp("plugin", "deactivate", SLUG)
    sh("rm wp-content/mu-plugins/%s.php" % SLUG)


def phase_uninstall():
    log("== uninstall")
    check("schedules left by the must-use copy exist before", bool(cron()), cron())
    pending = "_site_transient_versionbell_reporter_connect_1"
    wp("transient", "set", "versionbell_reporter_connect_1", "pending", "1800", "--network")
    check("a request to connect that nobody answered exists before", option(pending) is not None)
    wp("plugin", "uninstall", SLUG)
    check("uninstall deletes the settings and the state", option("versionbell_reporter_settings") is None and option("versionbell_reporter_state") is None)
    check("uninstall deletes the request to connect", option(pending) is None)
    check("uninstall removes every schedule", not cron(), cron())
    check("uninstall removes the notice dismissals", wp_rc("user", "meta", "get", "admin", "versionbell_reporter_dismissed").stdout.strip() == "")
    check("the plugin's files are gone", wp_rc("plugin", "is-installed", SLUG).returncode != 0)


def phase_multisite():
    log("== multisite: one inventory for the network")
    wp("core", "multisite-convert", "--title=VersionBell Network", root=True)
    wp("site", "create", "--slug=site2", "--title=Site 2")
    wp("config", "set", "VERSIONBELL_URL", MOCK_URL, "--type=constant", root=True)
    wp("config", "set", "VERSIONBELL_API_KEY", API_KEY, "--type=constant", root=True)
    settle()
    wp("plugin", "install", "/tmp/%s.zip" % SLUG)
    wp("plugin", "activate", SLUG, "--network")
    wp_rc("cron", "event", "delete", SEND)
    wp("plugin", "activate", "query-monitor", url=SITE2)
    wp("theme", "enable", "twentytwelve", "--network")
    wp("theme", "activate", "twentytwelve", url=SITE2)
    check("a change on site 2 schedules the report on the main site", len(sends()) == 1 and not cron(url=SITE2), [cron(), cron(url=SITE2)])
    n = requests_seen()
    wp("cron", "event", "run", SEND)
    rec = wait_request(n + 1)
    got = check_inventory("network report", rec, expected_inventory((None, SITE2)))
    check("a plugin active only on site 2 is not inactive", "inactive" not in got.get(PROJECT + "/wp/site/plugin/query-monitor", {}).get("tags", ["inactive"]))
    check("a theme active only on site 2 is not inactive", "inactive" not in got.get(PROJECT + "/wp/site/theme/twentytwelve", {}).get("tags", ["inactive"]))
    p = admin("page", network=True)
    check("Network Admin > Settings page", p["status"] == 200 and "Reporter" in p["h1"] and p["rows"].get("Reporting", "").startswith("Active."), [p["status"], p["h1"], p["rows"].get("Reporting")])
    p = admin("page")
    check("no settings page in the site admin of a network", p["status"] in (403, 404) and p["url_field"] is None, p["status"])


def phase_log():
    log("== PHP log")
    text = sh("cat wp-content/debug.log")
    ours = [l for l in text.splitlines() if re.search("versionbell[-_]reporter", l, re.I)]
    check("no PHP notice, warning or error from the plugin in debug.log", not ours, ours[:10])
    others = [l for l in text.splitlines() if l.strip()]
    if others:
        log("  (debug.log has %d other lines, e.g. %s)" % (len(others), others[0][:200]))


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--keep", action="store_true", help="leave the containers, network and volumes")
    ap.add_argument("--no-multisite", action="store_true")
    ap.add_argument("--record", action="store_true", help="write the first inventory to tests/sample-payload.json")
    a = ap.parse_args()
    started = time.time()
    global TMP
    TMP = tempfile.mkdtemp(prefix="vb-e2e-")
    crashed = False
    try:
        setup(build_zip(TMP))
        phase_activation(a.record)
        phase_debounce()
        phase_errors()
        phase_settings()
        phase_mu()
        phase_uninstall()
        if not a.no_multisite:
            phase_multisite()
        phase_log()
    except Exception:
        crashed = True
        log("CRASH: " + traceback.format_exc())
    finally:
        if a.keep:
            log("== kept: containers %s, %s, %s; network %s; volumes %s, %s" % (WP, MOCK, DB, NET, VOL_DB, VOL_WP))
        else:
            log("== cleanup")
            remove_all()
        for f in os.listdir(TMP):
            os.remove(os.path.join(TMP, f))
        os.rmdir(TMP)
    failed = [n for n, ok in RESULTS if not ok]
    log("\n%d checks, %d failed%s, %.0f s" % (len(RESULTS), len(failed), " (and the run crashed)" if crashed else "", time.time() - started))
    sys.exit(1 if failed or crashed else 0)


if __name__ == "__main__":
    main()
