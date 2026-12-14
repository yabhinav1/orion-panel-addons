#!/bin/sh
# The cloud helper (orion-cloud.cjs), for a small helper server: makes the Orion panel's free VPS at Oracle.
#   sudo sh install-cloud.sh PANEL_URL KEY      install or update (Admin -> Hosting -> Settings -> Free VPS shows the line)
#   sudo sh install-cloud.sh remove             stop and remove it (the settings file stays)
# Needs the Oracle account's key in /home/ubuntu/oci.
# The walled-off network for the VPS is made once, by hand, after the owner said yes:
#   sudo -u ubuntu node /opt/orion-cloud/orion-cloud.cjs net-make    (then put the subnet in /etc/orion-cloud.json)
set -e
DIR=$(cd "$(dirname "$0")" && pwd)
if [ "$1" = "remove" ]; then
    systemctl disable --now orion-cloud 2>/dev/null || true
    rm -f /etc/systemd/system/orion-cloud.service
    systemctl daemon-reload
    rm -rf /opt/orion-cloud
    echo "removed (the settings stay in /etc/orion-cloud.json)"
    exit 0
fi
PANEL="$1"
KEY="$2"
if [ -z "$PANEL" ] || [ ${#KEY} -lt 40 ]; then
    echo "use: sudo sh install-cloud.sh PANEL_URL KEY"
    exit 1
fi
[ -f /home/ubuntu/oci/oci.json ] || { echo "no Oracle key in /home/ubuntu/oci: this goes on the server that holds it"; exit 1; }
command -v node >/dev/null 2>&1 || DEBIAN_FRONTEND=noninteractive apt-get install -y -q nodejs
install -d /opt/orion-cloud
install -m 755 "$DIR/orion-cloud.cjs" /opt/orion-cloud/orion-cloud.cjs
# the settings: the panel and key from the command line; the subnet and the limit are kept from before
PANEL="$PANEL" KEY="$KEY" node -e '
const fs = require("fs"), f = "/etc/orion-cloud.json";
let old = {}; try { old = JSON.parse(fs.readFileSync(f, "utf8")); } catch {}
const c = { panel: process.env.PANEL, key: process.env.KEY, ociDir: "/home/ubuntu/oci", subnetId: old.subnetId || "", maxVps: old.maxVps ?? 1 };
fs.writeFileSync(f, JSON.stringify(c, null, 2) + "\n", { mode: 0o640 });'
chown root:ubuntu /etc/orion-cloud.json
chmod 640 /etc/orion-cloud.json
cat > /etc/systemd/system/orion-cloud.service <<'UNIT'
[Unit]
Description=Orion cloud helper: makes, stops, starts and deletes the panel's free VPS at Oracle
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
User=ubuntu
ExecStart=/usr/bin/node /opt/orion-cloud/orion-cloud.cjs run
Restart=always
RestartSec=30
Nice=10
MemoryMax=150M

[Install]
WantedBy=multi-user.target
UNIT
systemctl daemon-reload
systemctl enable orion-cloud >/dev/null 2>&1
systemctl restart orion-cloud
sleep 3
sudo -u ubuntu node /opt/orion-cloud/orion-cloud.cjs look
