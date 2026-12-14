#!/bin/sh
# Puts the Orion Failure Mail add-on (back) into the panel on orion. Safe to run again at any time.
#   sudo sh /srv/pterodactyl/orion-failure-mail-src/install-on-orion.sh
set -e
SRC=/srv/pterodactyl/orion-failure-mail-src
cd /srv/pterodactyl
docker compose exec -T panel rm -rf /tmp/orion-failure-mail
docker cp "$SRC" pterodactyl-panel-1:/tmp/orion-failure-mail >/dev/null
docker compose exec -T panel rm -f /tmp/orion-failure-mail/install-on-orion.sh
docker compose exec -T panel php artisan d:extensions:compile /tmp/orion-failure-mail /app/var/orion-failure-mail.rext | tail -1
docker compose exec -T panel php artisan extensions:install /app/var/orion-failure-mail.rext --enable | tail -2
docker compose exec -T panel mkdir -p /app/storage/extensions/orion-failure-mail
docker compose exec -T panel chown -R nginx:nginx /app/extensions /app/public/extensions /app/storage/extensions
# The background worker sends these notices; it only picks the add-on up when it starts again.
# This asks it to finish what it is doing and start fresh (no member notices anything).
docker compose exec -T -u nginx panel php artisan queue:restart | tail -1
docker compose exec -T panel php artisan extensions:list | grep orion-failure-mail
