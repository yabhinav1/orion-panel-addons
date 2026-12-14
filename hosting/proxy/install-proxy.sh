#!/bin/sh
# Installs orion-proxy (members' own domains, Orion Hosting 2.6) on a game machine.
#
#   sudo sh install-proxy.sh          install or update
#   sudo sh install-proxy.sh remove   stop it and take every member domain off this machine
#
# Needs: Caddy as the machine's web server (/etc/caddy/Caddyfile), ports 80 and 443 open to everyone,
# and the sleep helper's settings /etc/orion-sleep.json (panel address, machine key, machine number).
# Not for a machine whose web ports only take Cloudflare.
set -e
cd "$(dirname "$0")"
if [ "$(id -u)" != "0" ]; then echo "Run it with sudo."; exit 1; fi

if [ "${1:-}" = "remove" ]; then
  systemctl disable --now orion-proxy 2>/dev/null || true
  rm -f /etc/systemd/system/orion-proxy.service /etc/caddy/orion-proxies/*.caddy
  systemctl daemon-reload
  caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile >/dev/null 2>&1 && systemctl reload caddy
  echo "removed (the import line stays in the Caddyfile; with no files it does nothing)"
  exit 0
fi

[ -f /etc/orion-sleep.json ] || { echo "STOPPED: /etc/orion-sleep.json is missing (install the sleep helper first)."; exit 1; }
[ -f /etc/caddy/Caddyfile ] || { echo "STOPPED: no /etc/caddy/Caddyfile: Caddy is not this machine's web server."; exit 1; }
if [ -f /etc/orion-shield.conf ] && grep -q '^WEB_LOCK=1' /etc/orion-shield.conf; then
  echo "STOPPED: this machine's web ports only take Cloudflare (WEB_LOCK=1), so members' domains could not get certificates."; exit 1
fi

install -d -m 755 /opt/orion-proxy /etc/caddy/orion-proxies
install -m 755 orion-proxy.py /opt/orion-proxy/orion-proxy.py
cat > /etc/systemd/system/orion-proxy.service <<'UNIT'
[Unit]
Description=Orion: members' own domains on this machine (keeps /etc/caddy/orion-proxies in step with the panel)
After=network-online.target caddy.service
Wants=network-online.target

[Service]
ExecStart=/usr/bin/python3 /opt/orion-proxy/orion-proxy.py
Restart=always
RestartSec=30
MemoryMax=60M

[Install]
WantedBy=multi-user.target
UNIT
systemctl daemon-reload
systemctl enable orion-proxy >/dev/null 2>&1
systemctl restart orion-proxy
sleep 3
systemctl is-active orion-proxy && journalctl -u orion-proxy -n 3 --no-pager -o cat
