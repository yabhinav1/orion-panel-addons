#!/bin/sh
# Puts the Orion Subdomains add-on (back) into the panel on orion. Safe to run again at any time.
#   sudo sh /srv/pterodactyl/orion-subdomains-src/install-on-orion.sh
set -e
SRC=/srv/pterodactyl/orion-subdomains-src
cd /srv/pterodactyl
docker compose exec -T panel rm -rf /tmp/orion-subdomains
docker cp "$SRC" pterodactyl-panel-1:/tmp/orion-subdomains >/dev/null
docker compose exec -T panel rm -f /tmp/orion-subdomains/install-on-orion.sh
docker compose exec -T panel php artisan d:extensions:compile /tmp/orion-subdomains /app/var/orion-subdomains.rext | tail -1
docker compose exec -T panel php artisan extensions:install /app/var/orion-subdomains.rext --enable | tail -2
docker compose exec -T panel mkdir -p /app/storage/extensions/orion-subdomains
docker compose exec -T panel chown -R nginx:nginx /app/extensions /app/public/extensions /app/storage/extensions
docker compose exec -T panel php artisan extensions:list | grep orion-subdomains
