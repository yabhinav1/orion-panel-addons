#!/bin/sh
# Puts the Annie Mail add-on (back) into the panel on orion. Safe to run again at any time.
#   sudo sh /srv/pterodactyl/mail-src/install-on-orion.sh
set -e
SRC=/srv/pterodactyl/mail-src
cd /srv/pterodactyl
docker compose exec -T panel rm -rf /tmp/annie-mail
docker cp "$SRC" pterodactyl-panel-1:/tmp/annie-mail >/dev/null
docker compose exec -T panel rm -f /tmp/annie-mail/install-on-orion.sh
docker compose exec -T panel php artisan d:extensions:compile /tmp/annie-mail /app/var/annie-mail.rext | tail -1
docker compose exec -T panel php artisan extensions:install /app/var/annie-mail.rext --enable | tail -2
docker compose exec -T panel mkdir -p /app/storage/extensions/annie-mail
docker compose exec -T panel chown -R nginx:nginx /app/extensions /app/public/extensions /app/storage/extensions
docker compose exec -T panel supervisorctl restart queue-worker | tail -1
docker compose exec -T panel php artisan extensions:list | grep annie-mail
