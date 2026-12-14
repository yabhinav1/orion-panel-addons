#!/bin/sh
# Puts the Second Address add-on (back) into the panel on orion. Safe to run again at any time.
#   sudo sh /srv/pterodactyl/second-address-src/install-on-orion.sh
set -e
SRC=/srv/pterodactyl/second-address-src
cd /srv/pterodactyl
docker compose exec -T panel rm -rf /tmp/second-address
docker cp "$SRC" pterodactyl-panel-1:/tmp/second-address >/dev/null
docker compose exec -T panel rm -f /tmp/second-address/install-on-orion.sh
docker compose exec -T panel php artisan d:extensions:compile /tmp/second-address /app/var/second-address.rext | tail -1
docker compose exec -T panel php artisan extensions:install /app/var/second-address.rext --enable | tail -2
docker compose exec -T panel mkdir -p /app/storage/extensions/second-address
docker compose exec -T panel chown -R nginx:nginx /app/extensions /app/public/extensions /app/storage/extensions
docker compose exec -T panel php artisan extensions:list | grep second-address
