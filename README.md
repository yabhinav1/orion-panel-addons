# Orion panel add-ons

[![Check](https://github.com/yabhinav1/orion-panel-addons/actions/workflows/check.yml/badge.svg)](https://github.com/yabhinav1/orion-panel-addons/actions/workflows/check.yml) [![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

Add-ons for the [Reviactyl](https://github.com/reviactyl/panel) game panel, written for **Orion**, a small free host for Minecraft servers and Discord bots.

They are published as they run there. That means two things:

- They work, and they are in daily use on a live panel.
- They are site-specific in places: Orion's domain names, texts, prices and machine names appear in the code and in the default settings. Treat this repository as working reference code to adapt, not as a product you install with one click.

No keys, passwords or tokens are in this repository. Every add-on reads its secrets from a file or a setting on the server, never from the code.

## What it looks like

These are pages the `hosting` add-on puts in front of the panel, as visitors see them on Orion.

| Home page | Log in |
|---|---|
| ![Home page](docs/screenshots/home.png) | ![Log in page with Discord and Google buttons](docs/screenshots/login.png) |

| Status page | Help page |
|---|---|
| ![Status page with one box per machine](docs/screenshots/status.png) | ![Help page](docs/screenshots/help.png) |

The whole home page, with features, plans and the steps to start: [docs/screenshots/plans.png](docs/screenshots/plans.png).

## Where to start

- [docs/INSTALL.md](docs/INSTALL.md): how to install an add-on, and the settings file each one needs.
- [hosting/README.md](hosting/README.md): what the hosting add-on does, part by part.
- Every other folder has a short `README.md` of its own.

## What is here

| Folder | What it does |
|---|---|
| `hosting` | The big one. A hosting layer on top of the panel: public home page with plans, sign-up and log-in pages, a "My servers" page where members create, renew, upgrade and pay for servers, fixed plans and "pick your size" plans with sliders, stock and waiting lists, coupons, invites, online payment (Razorpay, NOWPayments), renewals with automatic suspension, daily backups, crash watch, support tickets, server sharing, own website domains, sleeping servers, VPS plans (made by hand, or a free one made at Oracle Cloud by a helper), and an owner area under Admin. |
| `signup` | Email-confirmed sign-up. An account is only created after the person presses the link mailed to them. Per-connection and per-mailbox limits, and a block list of throwaway mail services. |
| `discord-join` | Extends the panel's social login. A member who connects Discord can be added to a support server, and visitors can create an account in one click from a confirmed Discord or Google email. An existing account is never connected by email match alone. |
| `subdomains` | Gives a Minecraft server a name on a shared domain (through the Cloudflare API) or on the member's own domain, sets up Bedrock access with Geyser on a second port, and can route names through TCPShield or mc-router. |
| `type-changer` | A "Server Type" page on every server: the owner switches it to another egg (Paper, Fabric, Node.js bot, Python bot and so on) without a new server being made. |
| `server-presets` | A "Presets" button on the admin form for creating a server. |
| `mail` | Sends the panel's mail through one provider with a second one as fallback. |
| `failure-mail` | Makes the Email switch work for two panel notices that could not be mailed (failed installs, add-on errors). |
| `second-address` | Lets the panel answer under a second domain name. |
| `avatar-fix` | Repairs broken profile pictures for members with animated avatars. |
| `eggs` | Not an extension: PHP scripts run once inside the panel that adjust the stock Minecraft eggs (stable Paper builds only, newest Java first, whitelist off by default, lighter and faster defaults) and repair three stock types that came broken. |

## How an add-on is laid out

Each folder except `eggs` is one Reviactyl extension:

```
extension.json            name, version, author
backend/hooks/boot.php    runs on every request; binds classes, adds routes
backend/*.php             the add-on's own classes
backend/routes/*.php      routes, where the add-on has pages or an API
frontend/dist/*.js        a built page for the panel's server view, where there is one
public/*                  scripts and pictures served to the browser
install-on-orion.sh       how it is installed on Orion (see below)
```

## Installing one

The `install-on-orion.sh` in each extension folder shows the exact steps used on Orion, which runs the panel in Docker under `/srv/pterodactyl`. In short:

```sh
# copy the add-on folder into the panel container, then
php artisan d:extensions:compile /tmp/the-addon /app/var/the-addon.rext
php artisan extensions:install /app/var/the-addon.rext --enable
```

Paths and the container name in those scripts are Orion's. Change them for your own set-up.

Some add-ons expect a settings file with secrets on the server. The header comment of the add-on's `boot.php` or main class says which file and which fields. Without that file the add-on does nothing, or shows "not switched on yet".

The `hosting` add-on also has small helper services in its sub-folders (`sleep`, `store`, `burst`, `proxy`, `cloud`), each with its own install script. They are optional; each one's header says what it is for.

## Requirements

- Reviactyl panel (the add-ons use its extension system and its `App\` classes). They were written against the version current in December 2026.
- PHP 8.3 or newer, as the panel requires.

## Licence

MIT, see `LICENSE`. The file `hosting/public/scene.js` contains a bundled copy of [three.js](https://threejs.org), and `eggs/more-types.php` has start-up scripts adapted from [pelican-eggs](https://github.com/pelican-eggs/eggs); both are MIT licensed, see `NOTICE`.

## Status

This is one person's working code for one host. Issues and pull requests are welcome, but there is no promise of support. If you find a security problem, please open a private security advisory on this repository instead of a public issue.
