#!/bin/sh
# Puts the Orion Hosting add-on (back) into the panel on orion. Safe to run again at any time.
#   sudo sh /srv/pterodactyl/orion-hosting-src/install-on-orion.sh
# Since version 1.7 it also (re)installs the sleep helper on orion (sleep/install-helper.sh). The
# helper does nothing until "Sleeping" is switched on in Admin -> Hosting -> Settings.
set -e
SRC=/srv/pterodactyl/orion-hosting-src
cd /srv/pterodactyl
docker compose exec -T panel rm -rf /tmp/orion-hosting
docker cp "$SRC" pterodactyl-panel-1:/tmp/orion-hosting >/dev/null
docker compose exec -T panel rm -rf /tmp/orion-hosting/install-on-orion.sh /tmp/orion-hosting/sleep /tmp/orion-hosting/store /tmp/orion-hosting/cloud /tmp/orion-hosting/burst
docker compose exec -T panel php artisan d:extensions:compile /tmp/orion-hosting /app/var/orion-hosting.rext | tail -1
docker compose exec -T panel php artisan extensions:install /app/var/orion-hosting.rext --enable | tail -2
docker compose exec -T panel mkdir -p /app/storage/extensions/orion-hosting
docker compose exec -T panel chown -R nginx:nginx /app/extensions /app/public/extensions /app/storage/extensions
docker compose exec -T panel php artisan extensions:list | grep orion-hosting

# The sleep helper on this machine (machine number 1 in the panel). It asks the panel on its own
# address inside the machine, so it keeps working when Cloudflare or the outside address has trouble.
KEY=$(docker compose exec -T -u nginx panel php -r '
require "/app/vendor/autoload.php"; $a = require "/app/bootstrap/app.php";
$a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
foreach (glob("/app/extensions/orion-hosting/backend/OrionHosting*.php") as $f) { require_once $f; }
OrionHosting::ready(); echo "KEY=", OrionHostingSleep::key(), "\n";' 2>/dev/null | sed -n 's/^KEY=//p' | tail -1)
if [ ${#KEY} -ge 40 ]; then
    sh "$SRC/sleep/install-helper.sh" http://127.0.0.1:8081 "$KEY" 1
    # since 2.2: the backup helper (members' own storage), same key
    sh "$SRC/store/install-store.sh" http://127.0.0.1:8081 "$KEY" 1 || echo "backup helper NOT working: journalctl -u orion-store -n 30"
    # since 2.10: the burst helper (spare CPU while quiet, fair shares while busy), same settings
    sh "$SRC/burst/install-burst.sh" || echo "burst helper NOT working: journalctl -u orion-burst -n 30"
else
    echo "sleep and backup helpers NOT installed: the panel did not give its key (run this script again in a minute)"
fi
