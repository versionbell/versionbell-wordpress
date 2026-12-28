#!/usr/bin/env python3
"""Uses the plugin's admin pages over HTTP as a browser would: logs in, reads the settings page, submits its forms,
reads the dashboard notices and dismisses them. Prints one JSON object. Standard library only; run it with
python3 -I where the site is reachable (in the end-to-end test: inside the mock container, on the Docker network).

    WP_PASS=secret python3 -I admin_flow.py --base http://vb-e2e-wp --user admin ACTION [options]

ACTION
    page        the settings page, parsed
    save        submit the Connection form (--url, --key-env, --forget)
    send        press Send now
    connect     press Connect, follow the redirects to the service and back, then open the service's answer a second time
    dashboard   the notices of the dashboard
    dismiss     dismiss our notice (the AJAX call the X button makes), then reload the dashboard
    denied      what a user without the capability gets from the page and the three form handlers
    nononce     an administrator posting the forms without their nonce
--network uses the Network Admin pages. --secret-env NAME reports whether the value of that variable appears in any
page fetched (it must not: the API key is never shown).
"""
import argparse
import http.cookiejar
import json
import os
import re
import sys
import urllib.error
import urllib.parse
import urllib.request
from html import unescape
from html.parser import HTMLParser

class Page(HTMLParser):
    """Forms and their fields, notices, form-table rows, <pre> blocks and the <h1> of an admin page."""

    def __init__(self, html):
        super().__init__(convert_charrefs=True)
        self.forms, self.notices, self.rows, self.pres, self.h1 = [], [], [], [], ""
        self._form = None
        self._notice_depth = 0
        self._notice = None
        self._cell = None
        self._row = None
        self._pre = None
        self._in_h1 = False
        self._skip = 0
        self.feed(html)

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag in ("script", "style"):
            self._skip += 1
        if tag == "form":
            self._form = {"action": a.get("action", ""), "method": (a.get("method") or "get").lower(), "fields": []}
            self.forms.append(self._form)
        if tag in ("input", "button", "textarea", "select") and self._form is not None:
            self._form["fields"].append({"tag": tag, "name": a.get("name"), "type": (a.get("type") or "").lower(),
                                         "value": a.get("value", ""), "disabled": "disabled" in a,
                                         "checked": "checked" in a, "placeholder": a.get("placeholder"),
                                         "id": a.get("id")})
        if tag == "div":
            if self._notice is not None:
                self._notice_depth += 1
            elif "notice" in (a.get("class") or "").split():
                self._notice = {"class": a.get("class"), "text": ""}
                self._notice_depth = 1
        if tag == "tr":
            self._row = {"th": "", "td": ""}
        if tag in ("th", "td") and self._row is not None:
            self._cell = tag
        if tag == "pre":
            self._pre = ""
        if tag == "h1":
            self._in_h1 = True

    def handle_endtag(self, tag):
        if tag in ("script", "style") and self._skip:
            self._skip -= 1
        if tag == "form":
            self._form = None
        if tag == "div" and self._notice is not None:
            self._notice_depth -= 1
            if self._notice_depth == 0:
                self._notice["text"] = " ".join(self._notice["text"].split())
                self.notices.append(self._notice)
                self._notice = None
        if tag in ("th", "td"):
            self._cell = None
        if tag == "tr" and self._row is not None:
            if self._row["th"].strip():
                self.rows.append({"th": " ".join(self._row["th"].split()), "td": " ".join(self._row["td"].split())})
            self._row = None
        if tag == "pre" and self._pre is not None:
            self.pres.append(self._pre)
            self._pre = None
        if tag == "h1":
            self._in_h1 = False

    def handle_data(self, data):
        if self._skip:
            return
        if self._notice is not None:
            self._notice["text"] += data
        if self._row is not None and self._cell:
            self._row[self._cell] += data
        if self._pre is not None:
            self._pre += data
        if self._in_h1:
            self.h1 += data

    def form(self, action):
        for f in self.forms:
            if any(x["name"] == "action" and x["value"] == action for x in f["fields"]):
                return f
        return None

    def field(self, name):
        for f in self.forms:
            for x in f["fields"]:
                if x["name"] == name:
                    return x
        return None


class Redirects(urllib.request.HTTPRedirectHandler):
    """Follows redirects as usual and remembers their addresses."""

    def __init__(self):
        self.seen = []

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        self.seen.append(newurl)
        return super().redirect_request(req, fp, code, msg, headers, newurl)


class Browser:
    def __init__(self, base, secret=None):
        self.base = base.rstrip("/")
        self.jar = http.cookiejar.CookieJar()
        self.redirects = Redirects()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar), self.redirects)
        self.secret = secret
        self.leaked = False

    def request(self, url, data=None):
        url = urllib.parse.urljoin(self.base + "/", url)
        body = urllib.parse.urlencode(data).encode() if data is not None else None
        req = urllib.request.Request(url, data=body, headers={"User-Agent": "vb-e2e-admin-flow"})
        try:
            with self.opener.open(req, timeout=60) as r:
                status, final, html = r.status, r.geturl(), r.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as e:
            status, final, html = e.code, e.geturl(), e.read().decode("utf-8", "replace")
        if self.secret and self.secret in html:
            self.leaked = True
        return status, final, html

    def login(self, user, password):
        self.request("/wp-login.php")  # sets the test cookie
        status, final, html = self.request("/wp-login.php", {"log": user, "pwd": password, "wp-submit": "Log In",
                                                             "redirect_to": self.base + "/wp-admin/", "testcookie": "1"})
        if "/wp-admin/" not in final or 'id="login_error"' in html:
            sys.exit(json.dumps({"error": "login failed", "status": status, "url": final}))


def settings_url(network):
    return "/wp-admin/network/settings.php?page=versionbell-reporter" if network else "/wp-admin/options-general.php?page=versionbell-reporter"


def dashboard_url(network):
    return "/wp-admin/network/" if network else "/wp-admin/"


def describe_page(status, final, html):
    p = Page(html)
    url_field, key_field = p.field("versionbell_reporter_url"), p.field("versionbell_reporter_api_key")
    send_form = p.form("versionbell_reporter_send")
    send_button = next((x for x in send_form["fields"] if x["type"] == "submit"), None) if send_form else None
    save_form = p.form("versionbell_reporter_save")
    connect_form = p.form("versionbell_reporter_connect")
    connect_button = next((x for x in connect_form["fields"] if x["type"] == "submit"), None) if connect_form else None
    connected = re.search(r"<p><strong>(Connected[^<]*)</strong></p>", html)
    preview = None
    for pre in p.pres:
        try:
            preview = json.loads(pre)
        except ValueError:
            continue
    return {
        "status": status, "url": final, "h1": " ".join(p.h1.split()), "notices": p.notices,
        "rows": {r["th"]: r["td"] for r in p.rows},
        "url_field": url_field and {k: url_field[k] for k in ("value", "disabled", "placeholder")},
        "key_field": key_field and {k: key_field[k] for k in ("value", "disabled", "placeholder")},
        "forget_checkbox": p.field("versionbell_reporter_forget_key") is not None,
        "send_button": {"present": send_button is not None, "disabled": bool(send_button and send_button["disabled"])},
        "save_button": bool(save_form and any(x["type"] == "submit" for x in save_form["fields"])),
        "connect_button": connect_button and {k: connect_button[k] for k in ("value", "disabled")},
        "connected": unescape(connected.group(1)) if connected else None,
        "preview": preview,
    }


def submit(browser, page_html, page_url, action, overrides):
    p = Page(page_html)
    form = p.form(action)
    if form is None:
        sys.exit(json.dumps({"error": "form %s not found" % action}))
    data = {}
    for x in form["fields"]:
        if not x["name"] or x["disabled"] or x["type"] in ("submit", "button"):
            continue
        if x["type"] == "checkbox" and not x["checked"]:
            continue
        data[x["name"]] = x["value"]
    data.update(overrides)
    return browser.request(urllib.parse.urljoin(browser.base + page_url, form["action"]), data)


def our_notices(html):
    return [n for n in Page(html).notices if "versionbell-reporter-notice" in (n["class"] or "")]


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("action", choices=["page", "save", "send", "connect", "dashboard", "dismiss", "denied", "nononce"])
    ap.add_argument("--base", required=True)
    ap.add_argument("--user", required=True)
    ap.add_argument("--pass-env", default="WP_PASS")
    ap.add_argument("--network", action="store_true")
    ap.add_argument("--url")
    ap.add_argument("--key-env", help="name of the variable holding the API key to type")
    ap.add_argument("--forget", action="store_true")
    ap.add_argument("--secret-env")
    a = ap.parse_args()
    secret = os.environ.get(a.secret_env) if a.secret_env else None
    b = Browser(a.base, secret)
    b.login(a.user, os.environ[a.pass_env])
    out = {}
    page = settings_url(a.network)

    if a.action in ("page", "save", "send"):
        status, final, html = b.request(page)
        if a.action == "save":
            overrides = {}
            if a.url is not None:
                overrides["versionbell_reporter_url"] = a.url
            if a.key_env:
                overrides["versionbell_reporter_api_key"] = os.environ[a.key_env]
            if a.forget:
                overrides["versionbell_reporter_forget_key"] = "1"
            status, final, html = submit(b, html, page, "versionbell_reporter_save", overrides)
        elif a.action == "send":
            status, final, html = submit(b, html, page, "versionbell_reporter_send", {})
        out = describe_page(status, final, html)
    elif a.action == "connect":
        status, final, html = b.request(page)
        b.redirects.seen.clear()
        out = describe_page(*submit(b, html, page, "versionbell_reporter_connect", {}))
        seen = list(b.redirects.seen)
        # The names only: a code does not belong in the output of a test.
        out["asked"] = next((sorted(q for q, _v in urllib.parse.parse_qsl(urllib.parse.urlsplit(u).query)) for u in seen if "/connect/site?" in u), None)
        answer = next((u for u in seen if "versionbell_code=" in u), None)
        out["answered"] = answer is not None
        if answer:
            out["again"] = describe_page(*b.request(answer))
    elif a.action == "dashboard":
        status, final, html = b.request(dashboard_url(a.network))
        out = {"status": status, "ours": our_notices(html),
               "nonce": bool(re.search(r'"_ajax_nonce",\s*"[0-9a-f]+"', html))}
    elif a.action == "dismiss":
        status, final, html = b.request(dashboard_url(a.network))
        m = re.search(r'"_ajax_nonce",\s*"([0-9a-f]+)"', html)
        out["before"] = our_notices(html)
        if m:
            s, _f, body = b.request("/wp-admin/admin-ajax.php", {"action": "versionbell_reporter_dismiss", "_ajax_nonce": m.group(1)})
            out["ajax"] = {"status": s, "body": body[:200]}
        status, final, html = b.request(dashboard_url(a.network))
        out["after"] = our_notices(html)
    elif a.action in ("denied", "nononce"):
        s1, _f, _h = b.request(page)
        s2, _f, h2 = b.request("/wp-admin/admin-post.php", {"action": "versionbell_reporter_save", "versionbell_reporter_url": "https://attacker.example.org"})
        s3, _f, h3 = b.request("/wp-admin/admin-post.php", {"action": "versionbell_reporter_send"})
        s4, _f, _h = b.request("/wp-admin/admin-post.php", {"action": "versionbell_reporter_connect"})
        text = re.sub(r"<script.*?</script>|<style.*?</style>", " ", h2, flags=re.S)
        out = {"page": s1, "save": s2, "send": s3, "connect": s4, "save_text": " ".join(re.sub(r"<[^>]+>", " ", text).split())[:200]}
    out["secret_leak"] = b.leaked
    print(json.dumps(out))


if __name__ == "__main__":
    main()
