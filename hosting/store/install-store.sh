#!/bin/sh
# Puts the backup helper (orion-store) on a machine that holds game servers. Safe to run again.
#
#   sudo sh install-store.sh PANEL_ADDRESS KEY MACHINE_NUMBER
#       PANEL_ADDRESS   https://panel.annie.dpdns.org   (on orion itself: http://127.0.0.1:8081)
#       KEY             the machine key: the same one the sleep helper uses
#                       (Admin -> Hosting -> Settings -> Sleeping shows it)
#       MACHINE_NUMBER  the machine's number in the panel (Admin -> Nodes)
#   sudo sh install-store.sh remove        takes it off again
#
# On orion the add-on's own installer (install-on-orion.sh) runs this with the right values.
#
# What it sets up: rclone (from Ubuntu), /opt/orion-store/orion-store.py, its settings in
# /etc/orion-store.json (only root can read them: the key is in there) and the service
# "orion-store", which starts with the machine. It only does something when a member has connected
# their own storage and a backup is due.
#   look at it:   systemctl status orion-store      journalctl -u orion-store -n 50
set -e
HERE=$(cd "$(dirname "$0")" && pwd)

if [ "$1" = "remove" ]; then
    systemctl disable --now orion-store 2>/dev/null || true
    rm -f /etc/systemd/system/orion-store.service /etc/orion-store.json
    rm -rf /opt/orion-store
    systemctl daemon-reload
    echo "backup helper removed (rclone stays)"
    exit 0
fi

[ $# -eq 3 ] || { echo "use: sudo sh install-store.sh PANEL_ADDRESS KEY MACHINE_NUMBER   (or: remove)"; exit 1; }
command -v python3 >/dev/null || { echo "python3 is missing: sudo apt-get install -y python3"; exit 1; }
command -v rclone >/dev/null || { echo "installing rclone"; DEBIAN_FRONTEND=noninteractive apt-get install -y -q rclone >/dev/null; }
command -v rclone >/dev/null || { echo "rclone could not be installed"; exit 1; }

mkdir -p /opt/orion-store
cp "$HERE/orion-store.py" /opt/orion-store/orion-store.py
chmod 755 /opt/orion-store/orion-store.py
umask 077
python3 - "$1" "$2" "$3" <<'EOF'
import json, sys
json.dump({'panel': sys.argv[1], 'key': sys.argv[2], 'node': int(sys.argv[3])}, open('/etc/orion-store.json', 'w'))
EOF
chmod 600 /etc/orion-store.json
umask 022
cat > /etc/systemd/system/orion-store.service <<'EOF'
[Unit]
Description=Orion backup helper (sends backups to members' own storage)
After=network-online.target docker.service
Wants=network-online.target

[Service]
ExecStart=/usr/bin/python3 /opt/orion-store/orion-store.py
Restart=always
RestartSec=10
Nice=10
MemoryMax=600M

[Install]
WantedBy=multi-user.target
EOF
systemctl daemon-reload
systemctl enable orion-store >/dev/null 2>&1
systemctl restart orion-store
sleep 3
if systemctl is-active --quiet orion-store && python3 /opt/orion-store/orion-store.py look | grep -q "panel answers: yes"; then
    echo "backup helper is running and the panel answers it"
else
    echo "backup helper is NOT working: journalctl -u orion-store -n 30"
    exit 1
fi
