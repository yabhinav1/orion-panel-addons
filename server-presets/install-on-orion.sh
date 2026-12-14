#!/bin/sh
# Puts the Server Presets add-on (back) into the panel on orion. Safe to run again at any time.
#   sudo sh /srv/pterodactyl/server-presets-src/install-on-orion.sh
set -e
SRC=/srv/pterodactyl/server-presets-src
cd /srv/pterodactyl
docker compose exec -T panel rm -rf /tmp/server-presets
docker cp "$SRC" pterodactyl-panel-1:/tmp/server-presets >/dev/null
docker compose exec -T panel rm -f /tmp/server-presets/install-on-orion.sh
docker compose exec -T panel php artisan d:extensions:compile /tmp/server-presets /app/var/server-presets.rext | tail -1
docker compose exec -T panel php artisan extensions:install /app/var/server-presets.rext --enable | tail -2
docker compose exec -T panel mkdir -p /app/storage/extensions/server-presets
docker compose exec -T panel chown -R nginx:nginx /app/extensions /app/public/extensions /app/storage/extensions
docker compose exec -T panel php artisan extensions:list | grep server-presets
