# Installing an add-on

These add-ons were written for one host (Orion). Read the add-on's own `README.md` first and expect to change names, texts and prices before you use one.

## What you need

- A working [Reviactyl](https://github.com/reviactyl/panel) panel. The add-ons use its extension system and its `App\` classes, and were written against the version current in December 2026.
- Shell access to the machine the panel runs on.
- A copy of your panel's database before you start. The `hosting` and `subdomains` add-ons make tables of their own (named `orion_...`) and never drop one.

## The steps

Each extension folder has an `install-on-orion.sh`. It is the exact script used on Orion, where the panel runs in Docker under `/srv/pterodactyl` in a container named `pterodactyl-panel-1`. Change those two names to yours, or do the same by hand:

```sh
# 1. put the add-on folder where the panel can read it (here: a Docker panel)
docker cp ./signup pterodactyl-panel-1:/tmp/orion-signup

# 2. pack it and install it
docker compose exec -T panel php artisan d:extensions:compile /tmp/orion-signup /app/var/orion-signup.rext
docker compose exec -T panel php artisan extensions:install /app/var/orion-signup.rext --enable

# 3. check
docker compose exec -T panel php artisan extensions:list
```

Without Docker, run the same three `php artisan` commands in the panel's folder as the web server's user.

To take one off again: `php artisan extensions:remove ID` (the ID is in the add-on's `extension.json`).

Installing again over an older version is safe: every script here can be run again at any time.

## Settings files

Secrets are never in the code. An add-on that needs one reads a JSON file from the panel's `var` folder (`/app/var/` inside the container). Without its file the add-on does nothing, or its page says "not switched on yet".

| Add-on | File | Fields |
|---|---|---|
| `mail` | `annie-mail.json` | Two routes, `main` and `backup`, each with `host`, `port`, `user`, `pass`, `from_address`, `from_name` (SMTP logins). |
| `discord-join` | `orion-discord.json` | `bot_token` and `guild_id`: a Discord bot that is in your support server and may add members to it. |
| `subdomains` | `orion-subdomains.json` | `target_ip`, and `domains`: a list of `base_domain`, `zone_id`, `cloudflare_token`. Optional `machines` (node number to address) and `tcpshield_target` per domain. The top of `subdomains/backend/OrionSubdomains.php` has a full example. |
| `hosting` | `orion-notify.json` | `discord_webhook`: where the owner's alerts go (new orders, crashes, logins from somewhere new). Optional. |

Everything else is a setting, not a file:

- `signup/backend/settings.php` and `subdomains/backend/settings.php`: limits, blocked names, blocked mail services. Install again after a change.
- `second-address/backend/hooks/boot.php`: the list of extra names the panel may answer under.
- `server-presets/backend/presets.php`: the sizes behind the Presets button.
- `hosting`: everything is on the owner's page, **Admin -> Hosting -> Settings**, kept in the table `orion_hosting_settings`. The payment keys (`rzp_key_id`, `rzp_key_secret`, `np_api_key`, `np_ipn_secret`) are put in from the panel's command line and are never shown on a page; `hosting/backend/OrionHostingPay.php` names them.

## The hosting add-on's helpers

`hosting` works without them. Each adds one feature and has its own install script and a header that says what it does and what it will never do.

| Folder | Runs on | What it adds |
|---|---|---|
| `hosting/sleep` | every machine with game servers | Stops a Minecraft server that stays empty and starts it when a player joins. Does nothing until Sleeping is switched on in the settings. |
| `hosting/store` | every machine with game servers | Sends a member's backups to their own S3-style bucket or Google Drive. |
| `hosting/burst` | every machine with game servers | Lets servers use more CPU while the machine is quiet. Needs the sleep helper's settings. |
| `hosting/proxy` | a machine with Caddy and open web ports | Members' own domains for a website or bot dashboard, with HTTPS. |
| `hosting/cloud` | a small separate server that holds an Oracle Cloud key | Makes, stops and deletes free VPS machines at Oracle. The panel itself never holds the cloud key. |

The helpers talk to the panel with a machine key shown under **Admin -> Hosting -> Settings**. Keep it to yourself: it is what lets a machine report to the panel.

## What you will want to change

- **Names and addresses.** Orion's domain names are in default settings and some texts (`annie.monster`, `annie.dpdns.org`, `orionmc.dpdns.org`). Search for them.
- **Texts.** The rules, privacy text, help answers and plan descriptions in `hosting/backend/OrionHosting.php` are Orion's.
- **Money.** Prices are in rupees for visitors from the home country and in dollars for everyone else (setting `home_country`).
- **Your web server.** The login alert, sign-up limits and country detection use the visitor address your web server hands to the panel. Your web server must write `X-Forwarded-For` itself and must not pass on a `CF-Connecting-IP` header that did not come from Cloudflare.
