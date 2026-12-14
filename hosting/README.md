# hosting

A hosting business in front of the panel: public pages, plans, orders, payments and the care of the servers afterwards. The panel itself is only used to run the servers.

Version 2.14.2. The main class is `backend/OrionHosting.php`; each part below is one file next to it.

## Pages

| Address | What it is |
|---|---|
| `/home` (and `/` for visitors) | Home page with features, plans and prices. |
| `/login`, `/register` | The site's own log in and sign-up pages, for the panel's accounts. Buttons for Discord and Google when the panel has them set up. |
| `/my-servers` | Where a member creates, renews, upgrades, pays for, shares and deletes servers, and opens support tickets. |
| `/status` | Every machine now, and day by day for the last 30 days. |
| `/rules`, `/privacy`, `/contact`, `/help` | Texts, all editable in the settings. |
| `/s/ID` | A server's public page (online, players, address), if its owner left it on. |
| `/log/ID` | A log someone shared from a server's Console page. |
| Admin -> Hosting | The owner's area: plans, stock, orders, tickets, coupons, VPS, settings. |

## Parts

| File | What it does |
|---|---|
| `OrionHosting.php` | Plans, stock, orders, renewing. Free plans are made at once and renewed with one press; paid plans are orders. Not renewed means suspended; a free server is deleted later, a paid one never. "Pick your size" plans with sliders. Rupees or dollars by the visitor's country. |
| `OrionHostingPay.php` | Online payment with Razorpay (UPI, cards) and NOWPayments (crypto). The panel checks every payment with the payment company itself before it counts, then approves the order. |
| `OrionHostingDeals.php` | Longer periods with a discount, coupon codes, invite links that give extra days, a Discord role for paying customers. |
| `OrionHostingCare.php` | Crash watch with a limited number of automatic restarts, nightly backups, usage graphs, and the door a Discord bot uses to list and start a member's servers. |
| `OrionHostingSleep.php` | Sleeping servers: an empty Minecraft server is stopped and woken when a player joins. Off by default. |
| `OrionHostingStore.php` | Backups to the member's own S3-style bucket or Google Drive. |
| `OrionHostingShare.php` | "Manage" (start, stop, usage, without opening the panel) and sharing a server with another member. |
| `OrionHostingTickets.php` | Support tickets, answered by mail and on the member's page. |
| `OrionHostingProxy.php` | A member's own domain for a website or bot dashboard, with HTTPS. |
| `OrionHostingPull.php` | Makes Google Drive, Dropbox and GitHub share links work in the Files page's "URL Download". |
| `OrionHostingLogs.php` | "Share log" on the Console page. Addresses, bot tokens and passwords are hidden first. |
| `OrionHostingVps.php` | VPS plans: machines the owner makes by hand and hands over through the site. |
| `OrionHostingCloud.php` | Free VPS machines made automatically at Oracle Cloud by a helper that holds the cloud key. |
| `OrionHostingWatch.php` | Alerts: Discord messages to members, numbers for a daily report, automatic suspension of crypto miners on free plans, a pause for free plans when a machine is busy, and a notice when the owner logs in from somewhere new. |
| `OrionHostingGate.php` | Decides which requests the pages above answer, and checks the keys of the helpers. |
| `OrionHostingPages.php`, `OrionHostingAdmin.php`, `OrionHostingAdminMore.php` | The pages themselves. |

## Helpers

`sleep`, `store`, `burst`, `proxy` and `cloud` are small services for the machines. They are optional; see [docs/INSTALL.md](../docs/INSTALL.md).

## The home page's picture

`public/scene.js` draws the floating island on the home page. It is built from `scene-src/scene.js` and three.js; `scene-src/BUILD.txt` says how.

## Things to know before you use it

- It is one host's code. Names, texts and prices are Orion's; see "What you will want to change" in the install guide.
- Money: every online payment is confirmed with the payment company's own API before an order is approved. A payment that cannot be matched stays waiting for the owner.
- An existing account is never connected to Discord or Google by a matching email alone.
