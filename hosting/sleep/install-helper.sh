#!/bin/sh
# Puts the sleep helper (orion-sleep) on a machine that holds game servers. Safe to run again.
#
#   sudo sh install-helper.sh PANEL_ADDRESS KEY MACHINE_NUMBER
#       PANEL_ADDRESS   https://panel.annie.dpdns.org
#       KEY             shown on the owner's page: Admin -> Hosting -> Settings -> Sleeping
#       MACHINE_NUMBER  the machine's number in the panel (orion is 1; Admin -> Nodes shows it)
#   sudo sh install-helper.sh remove        takes it off again (firewall lines included)
#
# On orion itself there is nothing to type: the add-on's own installer
# (/srv/pterodactyl/orion-hosting-src/install-on-orion.sh) runs this with the right values.
#
# What it sets up: /opt/orion-sleep/orion-sleep.py, its settings in /etc/orion-sleep.json
# (only root can read them: the key is in there) and the service "orion-sleep", which starts with
# the machine. The helper does nothing until "Sleeping" is switched on in the panel.
#   look at it:   systemctl status orion-sleep      journalctl -u orion-sleep -n 50
set -e
HERE=$(cd "$(dirname "$0")" && pwd)

if [ "$1" = "remove" ]; then
    systemctl disable --now orion-sleep 2>/dev/null || true
    [ -f /opt/orion-sleep/orion-sleep.py ] && [ -f /etc/orion-sleep.json ] && python3 /opt/orion-sleep/orion-sleep.py clean || true
    rm -f /etc/systemd/system/orion-sleep.service /etc/orion-sleep.json
    rm -rf /opt/orion-sleep
    systemctl daemon-reload
    echo "sleep helper removed"
    exit 0
fi

[ $# -eq 3 ] || { echo "use: sudo sh install-helper.sh PANEL_ADDRESS KEY MACHINE_NUMBER   (or: remove)"; exit 1; }
command -v python3 >/dev/null || { echo "python3 is missing: sudo apt-get install -y python3"; exit 1; }
command -v iptables >/dev/null || { echo "iptables is missing: sudo apt-get install -y iptables"; exit 1; }
command -v docker >/dev/null || { echo "docker is missing: this is not a machine with game servers"; exit 1; }

mkdir -p /opt/orion-sleep
cp "$HERE/orion-sleep.py" /opt/orion-sleep/orion-sleep.py
chmod 755 /opt/orion-sleep/orion-sleep.py
umask 077
python3 - "$1" "$2" "$3" <<'EOF'
import json, sys
json.dump({'panel': sys.argv[1], 'key': sys.argv[2], 'node': int(sys.argv[3]), 'port': 25400}, open('/etc/orion-sleep.json', 'w'))
EOF
chmod 600 /etc/orion-sleep.json
umask 022
cat > /etc/systemd/system/orion-sleep.service <<'EOF'
[Unit]
Description=Orion sleep helper (puts empty game servers to sleep and wakes them up)
After=network-online.target docker.service
Wants=network-online.target

[Service]
ExecStart=/usr/bin/python3 /opt/orion-sleep/orion-sleep.py
ExecStopPost=/usr/bin/python3 /opt/orion-sleep/orion-sleep.py clean
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
EOF
systemctl daemon-reload
systemctl enable orion-sleep >/dev/null 2>&1
systemctl restart orion-sleep
sleep 3
if systemctl is-active --quiet orion-sleep; then
    echo "sleep helper is running (it does nothing until Sleeping is switched on in the panel)"
else
    echo "sleep helper did NOT start: journalctl -u orion-sleep -n 30"
    exit 1
fi
