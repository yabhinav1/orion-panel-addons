#!/bin/sh
# Puts the Orion Discord Join add-on (back) into the panel on orion. Safe to run again at any time.
#   sudo sh /srv/pterodactyl/orion-discord-join-src/install-on-orion.sh
set -e
SRC=/srv/pterodactyl/orion-discord-join-src
cd /srv/pterodactyl
docker compose exec -T panel rm -rf /tmp/orion-discord-join
docker cp "$SRC" pterodactyl-panel-1:/tmp/orion-discord-join >/dev/null
docker compose exec -T panel rm -f /tmp/orion-discord-join/install-on-orion.sh
docker compose exec -T panel php artisan d:extensions:compile /tmp/orion-discord-join /app/var/orion-discord-join.rext | tail -1
docker compose exec -T panel php artisan extensions:install /app/var/orion-discord-join.rext --enable | tail -2
docker compose exec -T panel mkdir -p /app/storage/extensions/orion-discord-join
docker compose exec -T panel chown -R nginx:nginx /app/extensions /app/public/extensions /app/storage/extensions
docker compose exec -T panel php artisan extensions:list | grep orion-discord-join
