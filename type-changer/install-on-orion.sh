#!/bin/sh
# Puts the Server Type add-on (back) into the panel on orion. Safe to run again at any time,
# for example after the panel was updated or the add-on's files were changed.
#   sudo sh /srv/pterodactyl/type-changer-src/install-on-orion.sh
set -e
SRC=/srv/pterodactyl/type-changer-src
cd /srv/pterodactyl
docker compose exec -T panel rm -rf /tmp/type-changer
docker cp "$SRC" pterodactyl-panel-1:/tmp/type-changer >/dev/null
docker compose exec -T panel rm -f /tmp/type-changer/install-on-orion.sh
docker compose exec -T panel php artisan d:extensions:compile /tmp/type-changer /app/var/type-changer.rext | tail -1
docker compose exec -T panel php artisan extensions:install /app/var/type-changer.rext --enable | tail -2
docker compose exec -T panel mkdir -p /app/storage/extensions/type-changer
docker compose exec -T panel chown -R nginx:nginx /app/extensions /app/public/extensions /app/storage/extensions
docker compose exec -T panel php artisan extensions:list | grep type-changer
