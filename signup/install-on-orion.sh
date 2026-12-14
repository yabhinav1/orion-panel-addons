#!/bin/sh
# Puts the Orion Sign-up add-on (back) into the panel on orion. Safe to run again at any time.
#   sudo sh /srv/pterodactyl/orion-signup-src/install-on-orion.sh
set -e
SRC=/srv/pterodactyl/orion-signup-src
cd /srv/pterodactyl
docker compose exec -T panel rm -rf /tmp/orion-signup
docker cp "$SRC" pterodactyl-panel-1:/tmp/orion-signup >/dev/null
docker compose exec -T panel rm -f /tmp/orion-signup/install-on-orion.sh
docker compose exec -T panel php artisan d:extensions:compile /tmp/orion-signup /app/var/orion-signup.rext | tail -1
docker compose exec -T panel php artisan extensions:install /app/var/orion-signup.rext --enable | tail -2
docker compose exec -T panel mkdir -p /app/storage/extensions/orion-signup
docker compose exec -T panel chown -R nginx:nginx /app/extensions /app/public/extensions /app/storage/extensions
docker compose exec -T panel php artisan extensions:list | grep orion-signup
