#!/bin/sh
# Puts the burst helper (orion-burst) on a machine that holds game servers. Safe to run again.
# It needs the sleep helper's settings (/etc/orion-sleep.json), so install the sleep helper first.
#
#   sudo sh install-burst.sh            install or update
#   sudo sh install-burst.sh remove     take it off again (every server goes back to its normal limit)
#
# What it does: lets servers use up to twice their CPU limit while the machine is quiet, puts them
# back to normal when it is busy, and gives paid servers a bigger share (orion-burst.py says more).
#   look at it:   systemctl status orion-burst      journalctl -u orion-burst -n 50
#   dry run:      sudo python3 /opt/orion-burst/orion-burst.py look
set -e
HERE=$(cd "$(dirname "$0")" && pwd)

if [ "$1" = "remove" ]; then
    systemctl disable --now orion-burst 2>/dev/null || true
    rm -f /etc/systemd/system/orion-burst.service
    rm -rf /opt/orion-burst
    systemctl daemon-reload
    echo "burst helper removed"
    exit 0
fi

[ -f /etc/orion-sleep.json ] || { echo "the sleep helper's settings (/etc/orion-sleep.json) are missing: install the sleep helper first"; exit 1; }
command -v python3 >/dev/null || { echo "python3 is missing: sudo apt-get install -y python3"; exit 1; }
command -v docker >/dev/null || { echo "docker is missing: this is not a machine with game servers"; exit 1; }

mkdir -p /opt/orion-burst
cp "$HERE/orion-burst.py" /opt/orion-burst/orion-burst.py
chmod 755 /opt/orion-burst/orion-burst.py
cat > /etc/systemd/system/orion-burst.service <<'EOF'
[Unit]
Description=Orion burst helper (spare CPU for servers while the machine is quiet, fair shares while busy)
After=network-online.target docker.service
Wants=network-online.target

[Service]
ExecStart=/usr/bin/python3 /opt/orion-burst/orion-burst.py
ExecStopPost=/usr/bin/python3 /opt/orion-burst/orion-burst.py clean
Restart=always
RestartSec=10

[Install]
WantedBy=multi-user.target
EOF
systemctl daemon-reload
systemctl enable orion-burst >/dev/null 2>&1
systemctl restart orion-burst
sleep 3
if systemctl is-active --quiet orion-burst; then
    echo "burst helper is running"
else
    echo "burst helper did NOT start: journalctl -u orion-burst -n 30"
    exit 1
fi
