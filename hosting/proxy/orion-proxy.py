#!/usr/bin/env python3
"""orion-proxy: members' own domains on this machine (Orion Hosting 2.6, OrionHostingProxy.php).

Every 20 seconds it asks the panel which domains this machine should answer for and where each goes
(a server port here = 127.0.0.1, or on another machine whose web ports are closed, like orion = that
machine's address; version 2.7) (/orion-hosting/sleep/proxies, the machine key from
/etc/orion-sleep.json) and keeps one small file
per domain in /etc/caddy/orion-proxies/ in step with that. Caddy gets the HTTPS certificate by
itself. After each change the whole Caddy setup is checked first; a domain Caddy refuses is taken
out again, so a member's domain can never break the machine's own sites or the engine's address.
It then checks each domain answers with a good certificate (from this machine, to 127.0.0.1:443)
and tells the panel: live, still setting up, or failed after 15 minutes.

  runs as:  orion-proxy.service (root: it writes into /etc/caddy and reloads Caddy)
  look:     sudo python3 /opt/orion-proxy/orion-proxy.py show
"""
import ipaddress, json, os, re, socket, ssl, subprocess, sys, time, urllib.parse, urllib.request

CONF = "/etc/orion-sleep.json"
DIR = "/etc/caddy/orion-proxies"
CADDYFILE = "/etc/caddy/Caddyfile"
IMPORT = "import /etc/caddy/orion-proxies/*.caddy"
EVERY = 20
GIVE_UP = 15 * 60
DOMAIN = re.compile(r"^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$")


def log(text):
    print(text, flush=True)


def api(conf, what, query):
    url = conf["panel"].rstrip("/") + "/orion-hosting/sleep/" + what + "?" + urllib.parse.urlencode(query)
    req = urllib.request.Request(url, headers={"Authorization": "Bearer " + conf["key"], "Accept": "application/json", "User-Agent": "orion-proxy"})
    with urllib.request.urlopen(req, timeout=20) as r:
        return json.loads(r.read().decode() or "{}")


def caddy_ok():
    r = subprocess.run(["caddy", "validate", "--config", CADDYFILE, "--adapter", "caddyfile"], capture_output=True, text=True)
    return r.returncode == 0, (r.stderr or r.stdout).strip().splitlines()[-1:] if r.returncode else []


def reload():
    subprocess.run(["systemctl", "reload", "caddy"], check=False)


def ensure_import():
    os.makedirs(DIR, exist_ok=True)
    text = open(CADDYFILE).read()
    if IMPORT in text:
        return
    with open(CADDYFILE, "a") as f:
        f.write("\n# Orion: members' own domains (one file each, written by orion-proxy; see /opt/orion-proxy)\n" + IMPORT + "\n")
    ok, why = caddy_ok()
    if ok:
        reload()
        log("added the import line to the Caddyfile")
    else:
        open(CADDYFILE, "w").write(text)
        raise SystemExit("Caddy refused the import line, left the Caddyfile as it was: %s" % why)


def body(p):
    return ("# Orion: a member's own domain (server %s, entry %d). Written by orion-proxy: changes here are overwritten.\n"
            "%s {\n\treverse_proxy %s:%d\n}\n") % (p["server"], p["id"], p["domain"], p["host"], p["port"])


def https_ok(domain):
    """A good certificate for the domain, asked from this machine's own web server."""
    ctx = ssl.create_default_context()
    try:
        with socket.create_connection(("127.0.0.1", 443), timeout=8) as s:
            with ctx.wrap_socket(s, server_hostname=domain):
                return True
    except (OSError, ssl.SSLError):
        return False


def round_once(conf, seen, show=False):
    answer = api(conf, "proxies", {"node": conf["node"]})
    want = {}
    for p in answer.get("proxies", []):
        d = str(p.get("domain", "")).lower()
        try:
            port = int(p.get("port"))
        except (TypeError, ValueError):
            continue
        if DOMAIN.match(d) and 1 <= port <= 65535 and re.match(r"^[a-z0-9]{1,16}$", str(p.get("server", ""))):
            host = str(p.get("host") or "127.0.0.1")
            try:
                ipaddress.IPv4Address(host)   # only a plain address goes into Caddy's file
            except ValueError:
                continue
            want[d] = {"id": int(p["id"]), "domain": d, "host": host, "port": port, "server": p["server"], "state": p.get("state")}
    have = {f[:-6] for f in os.listdir(DIR) if f.endswith(".caddy")}
    new, changed = [], False
    for d, p in want.items():
        path = os.path.join(DIR, d + ".caddy")
        text = body(p)
        if not os.path.exists(path) or open(path).read() != text:
            open(path, "w").write(text)
            new.append(p)
            changed = True
    for d in have - set(want):
        os.remove(os.path.join(DIR, d + ".caddy"))
        seen.pop(d, None)
        changed = True
        log("removed %s" % d)
    if changed:
        ok, why = caddy_ok()
        if not ok:
            for p in new:
                os.remove(os.path.join(DIR, p["domain"] + ".caddy"))
                api(conf, "proxy-done", {"id": p["id"], "state": "failed", "note": "Our web server refused this domain."})
                want.pop(p["domain"], None)
                log("Caddy refused %s, taken out: %s" % (p["domain"], why))
            ok, why = caddy_ok()
        if ok:
            reload()
            log("Caddy reloaded (%d domains)" % len(want))
        else:
            log("Caddy setup still refused, not reloaded: %s" % why)
    now = time.time()
    for d, p in want.items():
        s = seen.setdefault(d, {"since": now, "told": None, "last": 0})
        if s["told"] == "live" and now - s["last"] < 600:
            continue      # a working one is looked at every 10 minutes
        good = https_ok(d)
        s["last"] = now
        state = "live" if good else ("failed" if now - s["since"] > GIVE_UP else "setting")
        note = "" if good else ("No HTTPS certificate after 15 minutes. Check the record points here and nothing blocks port 80; we keep trying."
                                if state == "failed" else "Getting the HTTPS certificate (about a minute).")
        if show:
            log("%-40s port %-5d %s" % (d, p["port"], state))
        if state != s["told"] or state != p["state"]:
            api(conf, "proxy-done", {"id": p["id"], "state": state, "note": note})
            s["told"] = state
            log("%s: %s" % (d, state))
        if good:
            s["since"] = now
    if show and not want:
        log("no domains on this machine")


def main():
    conf = json.load(open(CONF))
    ensure_import()
    seen = {}
    if "show" in sys.argv:
        round_once(conf, seen, show=True)
        return 0
    log("started; machine %s, panel %s" % (conf["node"], conf["panel"]))
    while True:
        try:
            round_once(conf, seen)
        except Exception as e:  # noqa: BLE001  (the panel away, a network hiccup: try again next round)
            log("round failed: %s" % e)
        time.sleep(EVERY)


if __name__ == "__main__":
    sys.exit(main())
