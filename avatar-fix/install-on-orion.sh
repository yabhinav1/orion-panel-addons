#!/bin/sh
# Puts the Orion Avatar Fix add-on (back) into the panel on orion. Safe to run again at any time.
#   sudo sh /srv/pterodactyl/orion-avatar-fix-src/install-on-orion.sh
set -e
SRC=/srv/pterodactyl/orion-avatar-fix-src
cd /srv/pterodactyl
docker compose exec -T panel rm -rf /tmp/orion-avatar-fix
docker cp "$SRC" pterodactyl-panel-1:/tmp/orion-avatar-fix >/dev/null
docker compose exec -T panel rm -f /tmp/orion-avatar-fix/install-on-orion.sh
docker compose exec -T panel php artisan d:extensions:compile /tmp/orion-avatar-fix /app/var/orion-avatar-fix.rext | tail -1
docker compose exec -T panel php artisan extensions:install /app/var/orion-avatar-fix.rext --enable | tail -2
docker compose exec -T panel mkdir -p /app/storage/extensions/orion-avatar-fix
docker compose exec -T panel chown -R nginx:nginx /app/extensions /app/public/extensions /app/storage/extensions
docker compose exec -T panel php artisan extensions:list | grep orion-avatar-fix
