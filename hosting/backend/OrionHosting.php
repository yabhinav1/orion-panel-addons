<?php

use App\Exceptions\DisplayException;
use App\Models\Allocation;
use App\Models\Egg;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use App\Repositories\Agent\DaemonMonitoringRepository;
use App\Repositories\Agent\DaemonServerStatusRepository;
use App\Services\Servers\BuildModificationService;
use App\Services\Servers\ServerCreationService;
use App\Services\Servers\ServerDeletionService;
use App\Services\Servers\SuspensionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;

/**
 * Orion Hosting: plans, stock, orders, renewing, and the numbers behind the status page.
 *
 *   Plans      what a member can get (free or paid), each with a stock number. Stock 0 = "Out of stock".
 *   Free plan  the server is made at once and the stock goes down by one. It lasts 7 days and the
 *              member presses "Renew" (free) to get 7 more.
 *   Paid plan  the member places an order; the owner approves it in the admin page once paid, and only
 *              then the server is made. It lasts 30 days; renewing and upgrading are orders too.
 *   Not renewed  the server is suspended. A FREE one is deleted 2 days later if it is still not
 *              renewed. A PAID one is never deleted by this: it stays suspended with its files.
 *              The member gets a mail before each step. All the numbers are settings.
 *   Machines   every machine ("node") in the panel is used. A new server goes to the machine with the
 *              most free memory, so a second machine added later is picked up without changes here.
 *
 * Paying: by hand (the owner shows a way to pay and approves the order), or online since
 * version 2.0 (OrionHostingPay.php). The pages are in OrionHostingPages.php (public) and OrionHostingAdmin.php (owner).
 */
final class OrionHosting
{
    public const ID = 'orion-hosting';

    /** Same number as in extension.json. Browsers fetch the home page's 3D file again when it changes. */
    public const VERSION = '2.14.2';

    /**
     * Since 2.10 (2026-12-09, the owner asked): every server may use this much disk as spare memory,
     * so a short spike slows it down instead of freezing it (the machines got swap the same day).
     */
    public const SERVER_SWAP = 512;

    /**
     * Since 2.10: a server's CPU limit is its plan's CPU times this, so Minecraft has room for the
     * bursts it needs at start and while players explore. Since 2.13.1 the pages show this real limit
     * (cpuShown), not the plan's own number: a member saw "100%" on the plan and "150%" in the panel.
     * On top of this the burst helper on each machine (burst/orion-burst.py) lifts the limit further
     * while the machine is quiet, and gives paid servers a bigger share when it is busy.
     */
    public const CPU_BOOST = 1.5;

    /** The CPU limit a server on this plan gets (100 = one core). */
    public static function cpuCap(object $plan): int
    {
        return max(1, (int) round((int) $plan->cpu * self::CPU_BOOST));
    }

    /** No machine has more cores than this (100 = one core), so no page promises more. Raise it with bigger machines. */
    public const CPU_SHOWN_MAX = 400;

    /** The CPU figure pages show for a plan: the limit its servers really get, never more than a machine has. Not for VPS plans (those show cores). */
    public static function cpuShown(object $plan): int
    {
        return min(self::cpuTop(), self::cpuCap($plan));
    }

    /**
     * The most CPU any page shows: what the machines really have (400 = four cores). It is the setting
     * cpu_shown_max, so it can follow the machines without a code change: set it to 200
     * when the machines have two cores.
     */
    public static function cpuTop(): int
    {
        $set = (int) self::setting('cpu_shown_max');

        return $set >= 100 && $set <= 6400 ? $set : self::CPU_SHOWN_MAX;
    }

    /** An order with no payment number is cancelled by itself after this many days. */
    public const ORDER_DAYS = 3;

    public const PLANS = 'orion_hosting_plans';

    public const ORDERS = 'orion_hosting_orders';

    public const SERVERS = 'orion_hosting_servers';

    public const SAMPLES = 'orion_hosting_samples';

    public const SETTINGS = 'orion_hosting_settings';

    public const WAITS = 'orion_hosting_waits';

    public const NOTES = 'orion_hosting_notes';

    /** Settings and what they are when nothing was saved yet. All of them can be changed in the admin page. */
    public const DEFAULTS = [
        'currency' => '₹',
        'hero_title' => 'Your Minecraft server, online in a minute.',
        'hero_text' => 'Pick a plan, choose a server type and play. Mods, plugins, modpacks, backups and your own address are built in. Discord bots run here too.',
        'location' => '',
        'discord_url' => '',
        'pay_text' => 'After you place an order, message us on Discord to pay. Your server is created as soon as the payment is confirmed.',
        'upi_id' => '',
        'upi_name' => '',
        // Visitors from the home country see the first price of a plan (currency sign above).
        // Everyone else sees the second price, in US dollars, and the text below.
        'home_country' => 'IN',
        'pay_text_intl' => 'Pay with one of the ways shown on your order, then type the payment or transaction ID there, or message us on Discord. Your server is created as soon as the payment is confirmed.',
        // The owner's own list of ways to pay (JSON, edited as rows in the admin page). Nothing is built in.
        'pay_methods' => '[]',
        'minecraft_types' => '2,20,21,22,4,3,23,24,1',
        'bot_types' => '15,16,26,27,18,28,19,29,30,12',
        'reserved_ports' => '19132-19139',
        'home_on_root' => '1',
        'orders_open' => '1',
        'free_days' => '7',
        'paid_days' => '30',
        'renew_window' => '3',
        'delete_days' => '2',
        'expire_on' => '1',
        // a free server only for members who connected these accounts (asked for only while that login is switched on in the panel)
        'free_needs_discord' => '1',
        'free_needs_google' => '1',
        'return_stock' => '1',
        // VPS plans: the systems a member can pick from, one per line (see OrionHostingVps.php)
        'vps_os' => "Ubuntu 24.04\nUbuntu 26.04\nUbuntu 22.04\nDebian 13\nDebian 12\nAlmaLinux 10\nAlmaLinux 9\nRocky Linux 9\nCentOS Stream 10\nOracle Linux 9",
        'announce_webhook' => '',
        'rules_text' => "No crypto mining of any kind.\nNo attacks, port scans, or anything that harms other people or networks.\nNo spam bots, raid bots, self-bots or token grabbers.\nNo illegal content, and nothing that breaks the rules of Discord or Minecraft.\nOne free server of each kind per person. Do not try to get around the limits of your plan.\nA server that breaks a rule is suspended or removed without warning, and the account can be closed.",
        'refund_text' => "If a paid server did not work for you, tell us within 48 hours of paying and you get your money back.\nAfter 48 hours there are no refunds for the days already paid.\nIf we cannot keep your server running, you get back the days you paid for and did not get.\nFree servers are free: there is nothing to refund.",
        // the privacy page (/privacy), one point per line
        'privacy_text' => "Your account: the username, name and email address you give us, and your password in scrambled form. We need them to log you in and to mail you.\nConnected accounts: when you log in with Discord or Google, or connect one, we get that account's ID, name and email address. We use them only to know it is one person per free server. With Discord we may also add you to our Discord server. We cannot read your messages, mails or files there.\nYour internet address: kept with logins and actions on your account for security, and used to show prices in your currency.\nYour servers: the files, worlds, backups and databases you put on them are stored on our machines. We look inside only to fix a problem you report or to check a broken rule.\nPayments: we never see or store card details. We keep the payment or transaction number you type in with your order, as proof of payment.\nMails: sign-up, receipts, renewal reminders and notices about your servers. No advertising.\nWe do not sell or share your data. Others that handle some of it for us: Cloudflare (the \"I am human\" check and our addresses), our mail delivery service, Google Fonts (the letters on these pages), and Discord or Google when you choose to log in with them.\nCookies: only the ones needed to keep you logged in and to keep forms safe. No tracking and no advertising cookies.\nDeleting: ask us in Discord and we delete your account, your servers and their files. Safety copies are gone within 30 days after that.",
        // version 1.7: longer periods, invites, the Discord customer role (OrionHostingDeals.php),
        // sleeping servers (OrionHostingSleep.php) and the help page
        'periods' => "3=5\n6=10\n12=15",
        'invite_on' => '1',
        'invite_days' => '7',
        'invite_counts' => 'server',
        'invite_max' => '10',
        'invite_text' => 'Give this link to a friend. When they sign up through it and {what}, you get {days} extra days on your server.',
        'customer_role' => '',
        'sleep_on' => '0',
        // version 2.14.1: the most CPU a page shows (400 = four cores); see cpuTop()
        'cpu_shown_max' => '400',
        'sleep_wake' => '1',
        'sleep_minutes' => '15',
        'sleep_motd' => 'Sleeping. Join to wake it up, it takes about a minute.',
        'sleep_kick' => 'Waking the server up. Join again in about a minute.',
        'sleep_key' => '',
        // version 2.4: free VPS (OrionHostingCloud.php): approve by hand or automatic, make at Oracle or by hand
        'vps_free_approve' => 'hand',
        'vps_free_make' => 'oracle',
        'cloud_key' => '',
        'help_text' => <<<'TXT'
## Minecraft servers

# How do I join my Minecraft server?
Open "My servers", press "Open in the panel" and start the server. Its address is on top of the console page: copy it into Minecraft under Multiplayer, Add Server.
The first start takes a minute or two. You may have to accept the Minecraft rules (EULA) once: the panel asks.
A new server starts with the whitelist **off**, so anyone with the address can join. To allow only your friends, type "whitelist on" in the console, then "whitelist add NAME" for each friend.

# Can Bedrock players (phone, console, Windows edition) join?
Yes, on Paper, Purpur, Fabric and NeoForge.
- Open the server in the panel and go to "Subdomain".
- Press the Bedrock button. It installs Geyser and gives the server a second port.
- Restart the server. The page shows the address and the port Bedrock players type in.

# How do I add plugins or mods?
- Open the server in the panel and go to "Mods & Plugins".
- Search, press Install, then restart the server.
- A plugin you downloaded yourself: upload the .jar into the "plugins" folder on the Files page. A mod goes into the "mods" folder.
Plugins need Paper or Purpur. Mods need Fabric, Forge or NeoForge: change that on the "Versions" page.

# How do I change the Minecraft version or install a modpack?
"Versions" switches between Paper, Purpur, Fabric, Forge and Vanilla and picks the version. "Modpacks" installs a whole modpack. **Make a backup first**: a modpack replaces the mods of the server, and going to an older version can break a world.

# How do I give my server a nicer address, or use my own domain?
Open the server in the panel and go to "Subdomain".
- **Free name:** type a name, pick one of our domains and save. Players join with that name, without a port.
- **Your own domain:** choose "My own domain", type it, and the page shows the records to add where you bought the domain (usually a CNAME and an SRV record). Add them, wait a few minutes and press Check.

# How do I open my website or bot dashboard at a web address?
Open the server in the panel and go to "Website domain". Your app has to listen on one of the server's ports, on 0.0.0.0 (not localhost). HTTPS is set up for you either way.
- **Free address:** type a name, pick a domain (like mybot.orionmc.dpdns.org), pick the port and press Get this address. Nothing else to do. A brand-new address can take a few minutes to open on some devices.
- **Your own domain:** choose "My own domain", type it (like app.example.com), pick the port and press Add domain. Add the one record the page shows where you bought the domain (on Cloudflare keep the cloud grey), then press Check.

# Who is playing, and is my server online?
Every server on a plan has a public page that shows whether it is online, the players and how to join. Find its link under Manage on "My servers" and share it with your friends.

## Discord bots

# How do I run a Discord bot?
- Pick a bot plan and the language your bot is written in (Node.js, Python, Bun, Java, Go and more).
- Upload your files on the Files page (you can upload a .zip and unpack it there).
- On the Startup page, set the file that starts your bot: "Main file" for Node.js and Bun (for example index.js), "App py file" for Python (for example bot.py).
- Put your bot token where your code expects it (most bots read it from a .env file), then press Start.
Packages are installed by themselves at every start: from package.json for Node.js and Bun, from requirements.txt for Python.
The ready-made bots (JMusicBot, Red) only need your bot token and your Discord ID on the Startup page.

# Can my bot update itself from GitHub?
Yes, for Node.js, Python and Bun. The server then downloads your code from GitHub and gets the newest version every time it starts.
- Open the server in the panel and go to "Startup".
- Paste your repository's address into "Git Repo Address" (for example https://github.com/you/my-bot).
- Set "Auto Update" to 1 and "User Uploaded Files" to 0. "Install Branch" can stay empty (the main branch).
- A **private** repository also needs "Git Username" and "Git Access Token" (on GitHub: Settings, Developer settings, Personal access tokens, with read access to that repository only).
- If the server already has files, delete them on the Files page. Then go to "Settings" and press Reinstall.
After that, push to GitHub and press Restart: the bot runs your newest code. Keep your token out of GitHub: put it in a .env file on the Files page (and .env in your .gitignore).

# Does my bot get a database?
Yes, when the plan has one: open the server in the panel and go to "Databases", press New database, and use the address, name, user and password shown there in your code.

## Your account and servers

# How do I keep a free server?
Press Renew on "My servers" when the page says so. We remind you before it runs out, by mail and, with Discord connected, by a DM from Annie. A free server that is not renewed is suspended and deleted 2 days later.

# How do I pay, renew or get a bigger plan?
All on "My servers". You can pay online, or an order shows other ways to pay. Paying for several months at once can be cheaper. A discount code goes into the "Code" field. Upgrade moves the server to a bigger plan and keeps its files.

# Can I control my servers from Discord?
Yes. Connect your Discord account on "My servers". Then type **-servers** to Annie, in any server she is in or in her DMs: you see your servers and can start, restart or stop them. Annie also sends you a DM when one of your servers keeps crashing, needs renewing, is suspended or gets an answer to a ticket. To get the DMs, allow messages from server members in your Discord privacy settings.

# How do I share a server with a friend?
On "My servers", press Manage on the server and then Share, and type your friend's username. They can start, stop and renew it, without seeing your email. You can also give a server away to another member from the same place.

# My server says "Sleeping". What is that?
Some plans stop a server while nobody is on it, to leave room for others. Just join: you are told it is waking up, and a minute later you can join again. Nothing is lost. Bedrock players cannot wake it: start it in the panel first.

# How do backups work?
Servers on a plan get a backup every night, kept for 7 days. To make one yourself: open the server in the panel, go to "Backups" and press Create. You can download a backup or put it back from there. Under Manage on "My servers" you can also send backups to your own storage (Google Drive or a storage bucket).

# How do I upload a big file?
The Files page uploads files up to 1 GB each. For bigger files:
- **From a link**: on the Files page press "URL Download" and paste an https link to the file. The server downloads it itself, at any size, as long as it fits in your storage. Google Drive and Dropbox share links work too: set the file to "Anyone with the link" first. A Drive folder does not work (zip it and share the zip). OneDrive, Mega and MediaFire links do not work.
- **SFTP**: install WinSCP or FileZilla (both free). The address and username are on the Settings page under "SFTP details", and the password is your panel password. There is no size limit.
A zip can be unpacked on the Files page afterwards: open the menu next to it and press "Unarchive". Keep room for both the zip and what is inside, then delete the zip.

# How do I show someone my server's log?
Open the server's Console page and press "Share log" at the right end of the command box. You get a link you can send to a friend, to our support or to an AI. IP addresses and bot tokens are hidden first. A Minecraft log goes to mclo.gs, a public log site; other servers get a page on our own site that is deleted after 30 days. Anyone with the link can read the log, so only share it with people you trust.

# Why does a free plan say "Busy right now"?
Our machines are full at the moment, so new free servers wait until there is room again. It goes back to normal by itself, usually within a few hours. Servers you already have are not affected.

## VPS

# How do I log in to my VPS?
The mail you got when it was ready has the address, the login name and the password. On Windows, Mac or Linux, open a terminal and type: ssh LOGIN@ADDRESS (the login name is "ubuntu" on Ubuntu and "opc" on Oracle Linux). Change the password after the first login with the command passwd.
On a free VPS, ports 22, 80, 443 and 25565 and Bedrock's 19132 are open from the internet.

## Help

# Something does not work
Look at the console first: the last red lines usually say what is wrong. Still stuck? Open a ticket on "My servers" (Help), or ask in our Discord, and tell us the name of your server.
TXT,
        // version 1.9: looking after servers (OrionHostingCare.php) and tickets (OrionHostingTickets.php)
        'crash_on' => '1',
        'crash_restarts' => '3',
        'backup_on' => '1',
        'backup_hour' => '3',
        // version 2.2: backups to the member's own storage (OrionHostingStore.php)
        'store_on' => '1',
        'drive_on' => '0',      // Google Drive: on once the Drive API and the return address are added in Google Cloud
        'public_on' => '1',
        'tickets_on' => '1',
        'gift_on' => '1',
        'machine_warn' => '1',
        // version 2.5 (OrionHostingWatch.php)
        'discord_dm' => '1',
        'abuse_suspend' => '1',
        'free_busy' => '1',
        'free_busy_memory' => '80',
        'login_alert' => '1',
        'hide_admin' => '1',      // version 2.7: admins' actions on members' servers stay out of their Activity log
        // version 2.6 (OrionHostingProxy.php)
        'proxy_on' => '1',
        'site_fallback' => '',      // '1' while the main domain is lost (set from outside through /orion-hosting/bot/fallback)
        'proxy_free_max' => '1',
        'proxy_paid_max' => '3',
        'proxy_hosts' => '',
        'sftp_hosts' => '',      // version 2.9: SFTP address shown per machine, like 1=sftp.example.com (for a machine whose own name goes through Cloudflare)
        'bot_key' => '',
        // version 2.0, paying online (OrionHostingPay.php). The keys are put in from the panel's command line, never shown.
        // version 2.0.1: the Contact page (/contact)
        'contact_email' => 'support@annie.monster',
        'pay_razorpay' => '1',
        'pay_crypto' => '1',
        'pay_site' => 'https://panel.annie.dpdns.org',
        'rzp_key_id' => '',
        'rzp_key_secret' => '',
        'np_api_key' => '',
        'np_ipn_secret' => '',
        'outside_api' => 'https://status.annie.monster/api/status-page/heartbeat/annie',
        'outside_page' => 'https://status.annie.monster/status/annie',
        'outside_panel' => '8',
        'outside_engine' => '9',
    ];

    private static bool $ready = false;

    private static ?array $settings = null;

    // ------------------------------------------------------------------ tables and settings

    /** Makes the tables the first time (and the starting plans). Cheap to call on every request. */
    public static function ready(): void
    {
        if (self::$ready) {
            return;
        }
        self::$ready = true;
        if (Cache::get('orion-hosting:tables') === 13) {
            return;
        }

        if (! Schema::hasTable(self::PLANS)) {
            Schema::create(self::PLANS, function (Blueprint $t): void {
                $t->increments('id');
                $t->string('name', 60);
                $t->string('kind', 20)->default('minecraft');
                $t->decimal('price', 10, 2)->default(0);
                $t->unsignedInteger('cpu')->default(100);
                $t->unsignedInteger('memory')->default(1024);
                $t->unsignedInteger('disk')->default(2048);
                $t->unsignedInteger('ports')->default(0);
                $t->unsignedInteger('backups')->default(0);
                $t->unsignedInteger('databases')->default(0);
                $t->integer('stock')->default(0);
                $t->unsignedInteger('per_user')->default(0);
                $t->boolean('visible')->default(true);
                $t->boolean('featured')->default(false);
                $t->integer('sort')->default(0);
                $t->string('blurb', 200)->default('');
                $t->timestamps();
            });
            self::seedPlans();
        }
        if (! Schema::hasTable(self::ORDERS)) {
            Schema::create(self::ORDERS, function (Blueprint $t): void {
                $t->increments('id');
                $t->unsignedInteger('user_id')->index();
                $t->unsignedInteger('plan_id');
                $t->string('plan_name', 60);
                $t->decimal('price', 10, 2)->default(0);
                $t->unsignedInteger('egg_id');
                $t->string('server_name', 80);
                $t->string('status', 20)->default('pending')->index();
                $t->unsignedInteger('server_id')->nullable();
                $t->string('note', 300)->default('');
                $t->string('admin_note', 300)->default('');
                $t->timestamp('handled_at')->nullable();
                $t->timestamps();
            });
        }
        // Orders can also be a renewal or an upgrade of a server that exists, and carry the
        // payment number the member typed in.
        Schema::table(self::ORDERS, function (Blueprint $t): void {
            if (! Schema::hasColumn(self::ORDERS, 'type')) {
                $t->string('type', 10)->default('new');
            }
            if (! Schema::hasColumn(self::ORDERS, 'target_server_id')) {
                $t->unsignedInteger('target_server_id')->nullable();
            }
            if (! Schema::hasColumn(self::ORDERS, 'pay_ref')) {
                $t->string('pay_ref', 80)->default('');
            }
            // The price of an order is in this currency (INR at home, USD elsewhere); country = where it was placed from.
            if (! Schema::hasColumn(self::ORDERS, 'currency')) {
                $t->string('currency', 3)->default('INR');
            }
            if (! Schema::hasColumn(self::ORDERS, 'country')) {
                $t->string('country', 2)->default('');
            }
        });
        // Every plan has a second price, in US dollars, for visitors from other countries.
        if (! Schema::hasColumn(self::PLANS, 'price_usd')) {
            // (done once, together with that: room for long payment numbers such as a crypto transaction hash)
            DB::statement('ALTER TABLE `'.self::ORDERS.'` MODIFY `pay_ref` VARCHAR(120) NOT NULL DEFAULT \'\'');
            Schema::table(self::PLANS, function (Blueprint $t): void {
                $t->decimal('price_usd', 10, 2)->default(0);
            });
            foreach (['Starter' => 1.99, 'Plus' => 2.99, 'Pro' => 4.49, 'Max' => 5.99, 'Bot Plus' => 0.99] as $name => $usd) {
                DB::table(self::PLANS)->where('name', $name)->where('price', '>', 0)->update(['price_usd' => $usd]);
            }
            // A paid plan somebody added by hand gets a rounded starting value, to be corrected in the admin page.
            foreach (DB::table(self::PLANS)->where('price', '>', 0)->where('price_usd', '<=', 0)->get() as $p) {
                DB::table(self::PLANS)->where('id', $p->id)->update(['price_usd' => max(0.99, round((float) $p->price / 50, 0) - 0.01)]);
            }
        }
        if (! Schema::hasTable(self::SERVERS)) {
            Schema::create(self::SERVERS, function (Blueprint $t): void {
                $t->unsignedInteger('server_id')->primary();
                $t->unsignedInteger('user_id')->index();
                $t->unsignedInteger('plan_id');
                $t->string('plan_name', 60);
                $t->decimal('price', 10, 2)->default(0);
                $t->timestamp('paid_until')->nullable();
                $t->timestamp('warned_at')->nullable();
                $t->timestamps();
            });
        }
        // stage: 0 fine, 1 reminder sent, 2 suspended because it was not renewed (since suspended_at).
        Schema::table(self::SERVERS, function (Blueprint $t): void {
            if (! Schema::hasColumn(self::SERVERS, 'stage')) {
                $t->unsignedTinyInteger('stage')->default(0);
            }
            if (! Schema::hasColumn(self::SERVERS, 'suspended_at')) {
                $t->timestamp('suspended_at')->nullable();
            }
            // The currency this server was bought in; it is renewed and upgraded in the same one.
            if (! Schema::hasColumn(self::SERVERS, 'currency')) {
                $t->string('currency', 3)->default('INR');
            }
        });
        if (! Schema::hasTable(self::SAMPLES)) {
            Schema::create(self::SAMPLES, function (Blueprint $t): void {
                $t->bigIncrements('id');
                $t->unsignedInteger('node_id');
                $t->timestamp('at')->index();
                $t->boolean('ok');
                $t->unsignedTinyInteger('cpu')->default(0);
                $t->unsignedTinyInteger('memory')->default(0);
                $t->unsignedTinyInteger('disk')->default(0);
                $t->unsignedInteger('running')->default(0);
                $t->index(['node_id', 'at']);
            });
        }
        if (! Schema::hasTable(self::SETTINGS)) {
            Schema::create(self::SETTINGS, function (Blueprint $t): void {
                $t->string('key', 60)->primary();
                $t->text('value')->nullable();
            });
        }
        if (! Schema::hasTable(self::WAITS)) {
            Schema::create(self::WAITS, function (Blueprint $t): void {
                $t->increments('id');
                $t->unsignedInteger('user_id');
                $t->unsignedInteger('plan_id')->index();
                $t->timestamp('created_at')->nullable();
                $t->unique(['user_id', 'plan_id']);
            });
        }
        if (! Schema::hasTable(self::NOTES)) {
            Schema::create(self::NOTES, function (Blueprint $t): void {
                $t->increments('id');
                $t->string('kind', 20)->default('info');
                $t->string('title', 120);
                $t->text('body')->nullable();
                $t->timestamp('ended_at')->nullable();
                $t->timestamp('created_at')->nullable();
            });
        }
        // VPS plans (OrionHostingVps.php): the list of machines the owner made by hand, and two fields
        // on an order: the system the member picked (filled in = the order is for a VPS) and which VPS.
        if (! Schema::hasTable(OrionHostingVps::TABLE)) {
            Schema::create(OrionHostingVps::TABLE, function (Blueprint $t): void {
                $t->increments('id');
                $t->unsignedInteger('user_id')->index();
                $t->unsignedInteger('plan_id');
                $t->string('plan_name', 60);
                $t->decimal('price', 10, 2)->default(0);
                $t->string('currency', 3)->default('INR');
                $t->string('name', 80);
                $t->string('os', 40)->default('');
                $t->string('address', 120)->default('');
                $t->string('login', 60)->default('');
                $t->text('secret')->nullable();
                $t->string('info', 300)->default('');
                $t->timestamp('paid_until')->nullable();
                $t->unsignedTinyInteger('stage')->default(0);
                $t->timestamp('warned_at')->nullable();
                $t->timestamps();
            });
        }
        Schema::table(self::ORDERS, function (Blueprint $t): void {
            if (! Schema::hasColumn(self::ORDERS, 'os')) {
                $t->string('os', 40)->default('');
            }
            if (! Schema::hasColumn(self::ORDERS, 'vps_id')) {
                $t->unsignedInteger('vps_id')->nullable();
            }
        });
        // version 1.7: coupon codes, invites, the customer role, sleeping servers
        OrionHostingDeals::ready();
        OrionHostingSleep::ready();
        OrionHostingShare::ready();      // version 1.8: sharing a server
        OrionHostingCare::ready();       // version 1.9: crash watch, daily backups, graphs, giving away
        OrionHostingTickets::ready();    // version 1.9: support tickets
        OrionHostingPay::ready();        // version 2.0: paying online
        // version 2.1: "pick your size" plans: the plan's settings, and the size picked on orders and VPS
        if (! Schema::hasColumn(self::PLANS, 'custom')) {
            Schema::table(self::PLANS, fn (Blueprint $t) => $t->text('custom')->nullable());
        }
        if (! Schema::hasColumn(self::ORDERS, 'spec')) {
            Schema::table(self::ORDERS, fn (Blueprint $t) => $t->string('spec', 40)->nullable());
        }
        if (! Schema::hasColumn(OrionHostingVps::TABLE, 'spec')) {
            Schema::table(OrionHostingVps::TABLE, fn (Blueprint $t) => $t->string('spec', 40)->nullable());
        }
        OrionHostingCloud::ready();      // version 2.4: free VPS made at Oracle
        OrionHostingWatch::ready();      // version 2.5: DMs, abuse, owner logins
        OrionHostingProxy::ready();      // version 2.6: members' own domains
        Cache::put('orion-hosting:tables', 13, 600);
    }

    private static function seedPlans(): void
    {
        $now = now();
        $rows = [
            // name, kind, price, cpu, memory, disk, ports, backups, databases, stock, per member, featured, sort, line under the name
            ['Free', 'minecraft', 0, 100, 2048, 5120, 1, 1, 0, 0, 1, 0, 10, 'Try it out with a few friends.'],
            ['Starter', 'minecraft', 99, 150, 3072, 10240, 1, 2, 1, 2, 0, 0, 20, 'A small survival world with a few plugins.'],
            ['Plus', 'minecraft', 149, 200, 4096, 15360, 2, 3, 1, 2, 0, 1, 30, 'Plugins or a light modpack for a group.'],
            ['Pro', 'minecraft', 229, 300, 6144, 25600, 2, 4, 2, 1, 0, 0, 40, 'Bigger modpacks and busy servers.'],
            ['Max', 'minecraft', 299, 400, 8192, 40960, 3, 5, 3, 1, 0, 0, 50, 'Heavy modpacks and lots of players.'],
            ['Bot Free', 'bot', 0, 50, 512, 1024, 0, 0, 0, 0, 1, 0, 10, 'One small Discord bot.'],
            ['Bot Plus', 'bot', 49, 100, 1024, 3072, 1, 1, 1, 3, 0, 0, 20, 'Bigger bots, music bots, a database.'],
        ];
        foreach ($rows as $r) {
            // The dollar prices are filled in right after, in ready(), where the column is added.
            DB::table(self::PLANS)->insert([
                'name' => $r[0], 'kind' => $r[1], 'price' => $r[2], 'cpu' => $r[3], 'memory' => $r[4], 'disk' => $r[5],
                'ports' => $r[6], 'backups' => $r[7], 'databases' => $r[8], 'stock' => $r[9], 'per_user' => $r[10],
                'visible' => 1, 'featured' => $r[11], 'sort' => $r[12], 'blurb' => $r[13], 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public static function settings(): array
    {
        if (self::$settings === null) {
            self::ready();
            $saved = [];
            foreach (DB::table(self::SETTINGS)->get() as $row) {
                $saved[$row->key] = (string) $row->value;
            }
            self::$settings = array_merge(self::DEFAULTS, array_intersect_key($saved, self::DEFAULTS));
        }

        return self::$settings;
    }

    public static function setting(string $key): string
    {
        return (string) (self::settings()[$key] ?? '');
    }

    public static function on(string $key): bool
    {
        return in_array(self::setting($key), ['1', 'true', 'on', 'yes'], true);
    }

    public static function days(string $key, int $min = 1): int
    {
        return max($min, (int) self::setting($key));
    }

    public static function saveSettings(array $values): void
    {
        self::ready();
        foreach (array_intersect_key($values, self::DEFAULTS) as $key => $value) {
            DB::table(self::SETTINGS)->updateOrInsert(['key' => $key], ['value' => (string) $value]);
        }
        self::$settings = null;
        // version 2.7: read by hooks/boot.php on every request, so kept as a cached flag
        Cache::forever('orion-hosting:hide-admin', self::on('hide_admin') ? 1 : 0);
    }

    // ------------------------------------------------------------------ plans, stock and room

    public static function plans(bool $hidden = false): array
    {
        self::ready();
        $query = DB::table(self::PLANS)->orderBy('kind', 'desc')->orderBy('sort')->orderBy('id');
        if (! $hidden) {
            $query->where('visible', 1);
        }

        return $query->get()->all();
    }

    public static function plan(int $id): ?object
    {
        self::ready();

        return DB::table(self::PLANS)->where('id', $id)->first();
    }

    // ------------------------------------------------------------------ prices by country

    /** 'INR' or 'USD' for the request being answered. Console jobs and anything without a visitor: INR. */
    private static string $currency = 'INR';

    /** The visitor's country for this request ('' when not known). */
    public static string $country = '';

    /** Call at the start of every page or API answer: works out the visitor's country and with it the currency. */
    public static function enter(Request $request): void
    {
        self::$country = self::countryOf(self::visitorIp($request));
        self::$currency = (self::$country === '' || self::$country === strtoupper(self::setting('home_country'))) ? 'INR' : 'USD';
    }

    public static function currency(): string
    {
        return self::$currency;
    }

    public static function country(): string
    {
        return self::$country;
    }

    /** The address the visitor really comes from (the panel sits behind a web server that passes it on). */
    public static function visitorIp(Request $request): string
    {
        $public = fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        $ip = (string) $request->ip();
        if ($public($ip)) {
            return $ip;
        }
        foreach (explode(',', (string) $request->headers->get('X-Forwarded-For', '')) as $part) {
            if ($public(trim($part))) {
                return trim($part);
            }
        }

        return $ip;
    }

    /** Where the two country lists are kept (made by geoRefresh). */
    public static function geoFile(int $version): string
    {
        return storage_path('extensions/'.self::ID.'/geo'.$version.'.bin');
    }

    /**
     * The two-letter country of an address, or '' when it is not in the list.
     * The lists are sorted ranges: 4 + 4 + 2 bytes each for IPv4, 16 + 16 + 2 for IPv6.
     */
    public static function countryOf(string $ip): string
    {
        try {
            if (str_starts_with(strtolower($ip), '::ffff:') && str_contains($ip, '.')) {
                $ip = substr($ip, 7);
            }
            $packed = @inet_pton($ip);
            if ($packed === false) {
                return '';
            }
            $wide = strlen($packed) === 16;
            $size = $wide ? 34 : 10;
            $half = $wide ? 16 : 4;
            $file = self::geoFile($wide ? 6 : 4);
            if (! is_file($file) || ($h = @fopen($file, 'rb')) === false) {
                return '';
            }
            $low = 0;
            $high = intdiv((int) filesize($file), $size) - 1;
            $found = '';
            while ($low <= $high) {
                $mid = intdiv($low + $high, 2);
                fseek($h, $mid * $size);
                $rec = (string) fread($h, $size);
                if (strlen($rec) < $size) {
                    break;
                }
                if (strcmp($packed, substr($rec, 0, $half)) < 0) {
                    $high = $mid - 1;
                } elseif (strcmp($packed, substr($rec, $half, $half)) > 0) {
                    $low = $mid + 1;
                } else {
                    $found = substr($rec, $half * 2, 2);
                    break;
                }
            }
            fclose($h);

            return preg_match('/^[A-Z]{2}$/', $found) ? $found : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Fetches the free country lists (ip-location-db "geo-whois-asn-country", public domain) and
     * rewrites the two files. Runs from the 15-minute job when the files are missing or over a
     * month old. A broken download leaves the old files in place.
     */
    public static function geoRefresh(bool $force = false): string
    {
        $dir = dirname(self::geoFile(4));
        if (! is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $fresh = fn (int $v): bool => is_file(self::geoFile($v)) && filemtime(self::geoFile($v)) > time() - 32 * 86400;
        if (! $force && $fresh(4) && $fresh(6)) {
            return 'fresh';
        }
        $base = 'https://cdn.jsdelivr.net/npm/@ip-location-db/geo-whois-asn-country/';
        $said = [];
        foreach ([4 => ['geo-whois-asn-country-ipv4.csv', 100000], 6 => ['geo-whois-asn-country-ipv6.csv', 20000]] as $version => [$name, $least]) {
            $csv = $dir.'/geo'.$version.'.csv';
            $out = self::geoFile($version).'.new';
            try {
                Http::timeout(120)->sink($csv)->get($base.$name)->throw();
                $in = fopen($csv, 'rb');
                $to = fopen($out, 'wb');
                $rows = 0;
                $last = '';
                $sorted = true;
                while (($line = fgets($in)) !== false) {
                    $p = explode(',', trim($line));
                    if (count($p) < 3 || ! preg_match('/^[A-Z]{2}$/', $p[2])) {
                        continue;
                    }
                    $a = @inet_pton($p[0]);
                    $b = @inet_pton($p[1]);
                    if ($a === false || $b === false || strlen($a) !== ($version === 4 ? 4 : 16) || strlen($a) !== strlen($b)) {
                        continue;
                    }
                    if (strcmp($a, $last) < 0) {
                        $sorted = false;
                        break;
                    }
                    $last = $a;
                    fwrite($to, $a.$b.$p[2]);
                    $rows++;
                }
                fclose($in);
                fclose($to);
                @unlink($csv);
                if (! $sorted || $rows < $least) {
                    @unlink($out);
                    throw new \RuntimeException('the list looks wrong ('.$rows.' rows'.($sorted ? '' : ', not in order').')');
                }
                rename($out, self::geoFile($version));
                $said[] = 'IPv'.$version.': '.$rows.' ranges';
            } catch (\Throwable $e) {
                @unlink($csv);
                @unlink($out);
                Log::warning('orion-hosting: country list IPv'.$version.' not refreshed: '.$e->getMessage());
                $said[] = 'IPv'.$version.': FAILED ('.$e->getMessage().')';
                // try again tomorrow, not every 15 minutes
                if (is_file(self::geoFile($version))) {
                    @touch(self::geoFile($version), time() - 31 * 86400);
                }
            }
        }

        return implode(', ', $said);
    }

    /** A plan's price in a currency. A paid plan with no dollar price yet falls back to its first price. */
    public static function priceOf(object $plan, ?string $currency = null): float
    {
        $currency ??= self::$currency;
        if ($currency === 'USD' && (float) $plan->price > 0 && (float) ($plan->price_usd ?? 0) > 0) {
            return (float) $plan->price_usd;
        }

        return (float) $plan->price;
    }

    // ------------------------------------------------------------------ "pick your size" plans (version 2.1)
    //
    // A plan whose "custom" field holds settings lets the member pick memory, storage and CPU with sliders.
    // The plan's own memory/disk/cpu are the smallest size; "custom" says the biggest, the steps and the
    // prices: {"step":[MB,MB,%],"max":[MB,MB,%],"inr":{"base","memory","disk","cpu","min"},"usd":{...}}
    // memory and disk are per GB, cpu per 100% above the first 100%. The plan's price and price_usd are
    // kept at the smallest size (shown as "From ...").
    // The picked size rides on the order ("spec" = "memory,disk,cpu") and is what the server is made with.

    public static function customOf(object $plan): ?array
    {
        $c = json_decode((string) ($plan->custom ?? ''), true);

        return is_array($c) && isset($c['max'], $c['inr']) && is_array($c['max']) && count($c['max']) === 3 ? $c : null;
    }

    /** Checks a custom-settings text from the admin page; returns it tidied, '' for none. */
    public static function customCheck(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        $c = self::customOf((object) ['custom' => $text]);
        if ($c === null) {
            throw new \InvalidArgumentException('"Pick your size" settings are not valid. Leave the field empty for a normal plan.');
        }

        return (string) json_encode($c);
    }

    private static function customPrice(array $c, string $cur, int $memory, int $disk, int $cpu): float
    {
        $r = $c[$cur] ?? null;
        if (! is_array($r)) {
            return 0.0;
        }
        $v = (float) ($r['base'] ?? 0) + $memory / 1024 * (float) ($r['memory'] ?? 0) + $disk / 1024 * (float) ($r['disk'] ?? 0)
            + max(0, $cpu - 100) / 100 * (float) ($r['cpu'] ?? 0);
        $v = max($v, (float) ($r['min'] ?? 0));

        return $cur === 'inr' ? (float) round($v) : round($v, 2);
    }

    /**
     * The plan at a picked size [memory MB, disk MB, cpu %], with its price and a name that says the size.
     * $strict: the size must be on the sliders (a new order); otherwise it is taken as it is (renewing a
     * server whose size is already set). A normal plan comes back unchanged.
     */
    public static function sized(object $plan, array $spec, bool $strict = true): object
    {
        $c = self::customOf($plan);
        if ($c === null) {
            return $plan;
        }
        [$m, $d, $u] = array_map('intval', array_values($spec) + [0, 0, 0]);
        if ($strict) {
            $min = [(int) $plan->memory, (int) $plan->disk, (int) $plan->cpu];
            $step = array_map(fn ($s) => max(1, (int) $s), (array) ($c['step'] ?? [1024, 1024, 50]));
            foreach ([[$m, 0, 'memory'], [$d, 1, 'storage'], [$u, 2, 'CPU']] as [$v, $i, $word]) {
                if ($v < $min[$i] || $v > (int) $c['max'][$i] || ($v - $min[$i]) % ($step[$i] ?? 1) !== 0) {
                    throw new DisplayException('Pick the '.$word.' with the slider.');
                }
            }
        }
        $out = clone $plan;
        $out->memory = $m;
        $out->disk = $d;
        $out->cpu = $u;
        $out->price = self::customPrice($c, 'inr', $m, $d, $u);
        $out->price_usd = self::customPrice($c, 'usd', $m, $d, $u);
        $cpu = ($plan->kind ?? '') === 'vps' ? OrionHostingVps::cores($out) : self::cpuShown($out).'% CPU';
        $out->name = mb_substr($plan->name.' ('.self::size($m).', '.self::size($d).', '.$cpu.')', 0, 60);
        $out->spec = $m.','.$d.','.$u;

        return $out;
    }

    /** The size picked on the order form (memory, disk in MB, cpu in %). */
    public static function specFrom(Request $request): array
    {
        return [(int) $request->input('memory'), (int) $request->input('disk'), (int) $request->input('cpu')];
    }

    /** An order's or VPS's saved size, or null. */
    public static function specOf(object $row): ?array
    {
        $parts = explode(',', (string) ($row->spec ?? ''));

        return count($parts) === 3 ? array_map('intval', $parts) : null;
    }

    /** What the order page needs to draw the sliders and work the price out while they move. */
    public static function customInfo(object $plan): ?array
    {
        $c = self::customOf($plan);
        if ($c === null) {
            return null;
        }
        $cur = self::currencyOf($plan) === 'USD' ? 'usd' : 'inr';

        return [
            'min' => [(int) $plan->memory, (int) $plan->disk, (int) $plan->cpu],
            'max' => array_map('intval', $c['max']),
            'step' => array_map('intval', (array) ($c['step'] ?? [1024, 1024, 50])),
            'rate' => array_map('floatval', (array) $c[$cur]),
            'whole' => $cur === 'inr',
            'symbol' => $cur === 'usd' ? '$' : self::setting('currency'),
            'cores' => ($plan->kind ?? '') === 'vps',
            // what the CPU slider shows: the real limit (plan number times boost, at most cpu_top); the price still counts the plan number
            'boost' => ($plan->kind ?? '') === 'vps' ? 1 : self::CPU_BOOST,
            'cpu_top' => self::cpuTop(),
        ];
    }

    /** The currency an amount for this plan is really in (see priceOf). */
    public static function currencyOf(object $plan, ?string $currency = null): string
    {
        $currency ??= self::$currency;

        return $currency === 'USD' && (float) ($plan->price_usd ?? 0) > 0 ? 'USD' : 'INR';
    }

    /** "₹99", "$1.99" or "Free". Give a plan (its price for the currency is used) or a plain amount. */
    public static function money(object|float $price, ?string $currency = null): string
    {
        $currency ??= self::$currency;
        if (is_object($price)) {
            $value = self::priceOf($price, $currency);
            $currency = self::currencyOf($price, $currency);
        } else {
            $value = (float) $price;
        }
        if ($value <= 0) {
            return 'Free';
        }
        $text = fmod($value, 1.0) === 0.0 ? number_format($value) : number_format($value, 2);

        return ($currency === 'USD' ? '$' : self::setting('currency')).$text;
    }

    /** Both prices of a plan, for places that are not for one visitor (Discord, the owner's page). */
    public static function bothPrices(object $plan): string
    {
        if ((float) $plan->price <= 0) {
            return 'Free';
        }

        return self::money($plan, 'INR').((float) ($plan->price_usd ?? 0) > 0 ? ' / '.self::money($plan, 'USD') : '');
    }

    public static function size(int $megabytes): string
    {
        if ($megabytes >= 1024) {
            $gb = $megabytes / 1024;

            return (fmod($gb, 1.0) === 0.0 ? (string) (int) $gb : number_format($gb, 1)).' GB';
        }

        return $megabytes.' MB';
    }

    /** Port numbers kept for something else (Bedrock), as a list of [from, to]. */
    private static function reservedPorts(): array
    {
        $ranges = [];
        foreach (preg_split('/[\s,]+/', self::setting('reserved_ports')) ?: [] as $part) {
            if (preg_match('/^(\d+)(?:-(\d+))?$/', $part, $m)) {
                $ranges[] = [(int) $m[1], (int) ($m[2] ?? $m[1])];
            }
        }

        return $ranges;
    }

    /**
     * Every machine with what is used and what is left. "Used" is what the servers on it were promised,
     * not what they happen to use right now.
     */
    public static function machines(): array
    {
        $out = [];
        foreach (Node::query()->orderBy('id')->get() as $node) {
            $used = Server::query()->where('node_id', $node->id)
                ->selectRaw('COALESCE(SUM(memory),0) as memory, COALESCE(SUM(disk),0) as disk, COUNT(*) as servers')->first();
            $memoryLimit = (int) $node->memory_overallocate < 0 ? PHP_INT_MAX : (int) floor($node->memory * (1 + $node->memory_overallocate / 100));
            $diskLimit = (int) $node->disk_overallocate < 0 ? PHP_INT_MAX : (int) floor($node->disk * (1 + $node->disk_overallocate / 100));
            $ports = Allocation::query()->where('node_id', $node->id)->whereNull('server_id');
            foreach (self::reservedPorts() as [$from, $to]) {
                $ports->whereNotBetween('port', [$from, $to]);
            }
            $out[] = [
                'node' => $node,
                'id' => (int) $node->id,
                'name' => (string) $node->name,
                'open' => (bool) $node->public && ! $node->isUnderMaintenance(),
                'servers' => (int) $used->servers,
                'memory_total' => (int) $node->memory,
                'memory_used' => (int) $used->memory,
                'memory_free' => max(0, $memoryLimit - (int) $used->memory),
                'disk_total' => (int) $node->disk,
                'disk_used' => (int) $used->disk,
                'disk_free' => max(0, $diskLimit - (int) $used->disk),
                'ports_free' => (int) $ports->count(),
            ];
        }

        return $out;
    }

    /** The machine a new server of this size would go to (the one with the most free memory), or null. */
    public static function room(int $memory, int $disk, ?array $machines = null, bool $free = false): ?array
    {
        $best = null;
        foreach ($machines ?? self::machines() as $m) {
            if ($free && OrionHostingWatch::busy($m['id'])) {
                continue;      // version 2.5: a busy machine takes no new free servers
            }
            if (! $m['open'] || $m['memory_free'] < $memory || $m['disk_free'] < $disk || $m['ports_free'] < 1) {
                continue;
            }
            if ($best === null || $m['memory_free'] > $best['memory_free']) {
                $best = $m;
            }
        }

        return $best;
    }

    /** Can this server grow to this plan on the machine it is on? */
    public static function fitsUpgrade(Server $server, object $plan, ?array $machines = null): bool
    {
        foreach ($machines ?? self::machines() as $m) {
            if ($m['id'] === (int) $server->node_id) {
                return $m['memory_free'] >= (int) $plan->memory - (int) $server->memory
                    && $m['disk_free'] >= (int) $plan->disk - (int) $server->disk;
            }
        }

        return false;
    }

    /** How many servers of this plan a member has, counting new orders that still wait. */
    private static function held(int $userId, int $planId): int
    {
        return (int) DB::table(self::SERVERS)->where('user_id', $userId)->where('plan_id', $planId)->count()
            + (int) DB::table(self::ORDERS)->where('user_id', $userId)->where('plan_id', $planId)->where('status', 'pending')->where('type', 'new')->count();
    }

    /**
     * Can this plan be taken right now? Returns [ok, label, why]. The label is the short badge
     * ("In stock", "2 left", "Out of stock"); why is a full sentence for the member.
     */
    public static function availability(object $plan, ?User $user = null, ?array $machines = null): array
    {
        $free = (float) $plan->price <= 0;
        if ((int) $plan->stock <= 0) {
            return [false, 'Out of stock', $free
                ? ('Free '.(($plan->kind ?? '') === 'vps' ? 'VPS' : 'servers').' are sold out right now. More are added from time to time.')
                : 'This plan is sold out right now.'];
        }
        $vps = ($plan->kind ?? '') === 'vps';
        if (! $vps && self::room((int) $plan->memory, (int) $plan->disk, $machines) === null) {
            return [false, 'Out of stock', 'This plan is sold out right now: our machines are full for this size.'];
        }
        if (! $vps && $free && self::room((int) $plan->memory, (int) $plan->disk, $machines, true) === null) {
            return [false, 'Busy right now', 'Our machines are busy, so new free servers wait until there is room again. Check back in a while.'];
        }
        $label = (int) $plan->stock <= 5 ? $plan->stock.' left' : 'In stock';
        if (! $free && ! self::on('orders_open')) {
            return [false, 'Orders closed', 'Orders are closed for the moment.'];
        }
        if ($user !== null) {
            if ((int) $plan->per_user > 0 && ($vps ? OrionHostingVps::held((int) $user->id, (int) $plan->id) : self::held((int) $user->id, (int) $plan->id)) >= (int) $plan->per_user) {
                return [false, $label, (int) $plan->per_user === 1 ? 'You already have this plan.' : 'You already have as many of this plan as one member can get.'];
            }
            if (! $free && DB::table(self::ORDERS)->where('user_id', $user->id)->where('status', 'pending')->count() >= 3) {
                return [false, $label, 'You already have orders waiting. Please wait for them to be handled first.'];
            }
        }

        return [true, $label, ''];
    }

    /** A type's name as members read it: "Vanilla Minecraft" -> "Vanilla", "golang generic" -> "Go". */
    public static function typeLabel(string $name): string
    {
        $short = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/\b(generic|minecraft|server)\b/i', '', $name)));
        $fixed = ['bungeecord' => 'BungeeCord', 'golang' => 'Go', 'java' => 'Java', 'deno' => 'Deno', 'python' => 'Python'];

        return $fixed[strtolower($short)] ?? ($short !== '' ? $short : $name);
    }

    /** The server types a member can pick for a kind of plan, as [id => name]. */
    public static function types(string $kind): array
    {
        $ids = array_values(array_filter(array_map('intval', preg_split('/[\s,]+/', self::setting($kind === 'bot' ? 'bot_types' : 'minecraft_types')) ?: [])));
        if ($ids === []) {
            return [];
        }
        $found = Egg::query()->whereIn('id', $ids)->pluck('name', 'id')->all();
        $out = [];
        foreach ($ids as $id) {
            if (isset($found[$id])) {
                $out[$id] = (string) $found[$id];
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ making and changing servers

    /**
     * The values a new server of a type starts with: [values, names of the ones the member must fill in].
     * Most types work with what the type itself suggests. A ready-made bot (JMusicBot, Red) needs
     * things only its owner knows, like the bot token: those get a stand-in here so the server can be
     * made, and the member types the real ones on the server's Startup page before the first start.
     */
    public static function startValues(Egg $egg): array
    {
        $values = [];
        $missing = [];
        foreach ($egg->variables as $variable) {
            $value = (string) $variable->default_value;
            $rules = (string) $variable->rules;
            $bad = false;
            try {
                $bad = \Illuminate\Support\Facades\Validator::make(['v' => $value], ['v' => $rules])->fails();
            } catch (\Throwable) {
                $bad = false;
            }
            if ($bad) {
                if (preg_match('/digits_between:(\d+)/', $rules, $m)) {
                    $value = str_repeat('0', max(1, (int) $m[1]));
                } elseif (preg_match('/(^|\|)(integer|numeric)(\||$)/', $rules)) {
                    $value = '0';
                } else {
                    $value = 'CHANGE-ME';
                }
            }
            // a required value that is empty, a stand-in, or says "your own" in so many words
            if ($bad || preg_match('/GET_YOUR_OWN|Change This/i', $value)) {
                $missing[] = (string) $variable->name;
            }
            $values[$variable->env_variable] = $value;
        }

        return [$values, $missing];
    }

    /** The things a member has to fill in on the Startup page for a type ([] for most), by type number. */
    public static function setupOf(int $eggId): array
    {
        static $known = [];
        if (! isset($known[$eggId])) {
            $egg = Egg::query()->with('variables')->find($eggId);
            $known[$eggId] = $egg ? self::startValues($egg)[1] : [];
        }

        return $known[$eggId];
    }

    /** Makes the server for a plan on the machine with the most room and remembers which plan it is on. */
    public static function makeServer(User $owner, object $plan, int $eggId, string $name, ?Carbon $paidUntil = null, ?string $currency = null): Server
    {
        $room = self::room((int) $plan->memory, (int) $plan->disk, null, (float) $plan->price <= 0);
        if ($room === null) {
            throw new DisplayException((float) $plan->price <= 0 && self::room((int) $plan->memory, (int) $plan->disk) !== null ? 'Our machines are busy, so new free servers wait until there is room again. Check back in a while.' : 'There is no room for this plan on any machine right now.');
        }
        $ports = Allocation::query()->where('node_id', $room['id'])->whereNull('server_id');
        foreach (self::reservedPorts() as [$from, $to]) {
            $ports->whereNotBetween('port', [$from, $to]);
        }
        $port = $ports->orderBy('port')->first();
        if ($port === null) {
            throw new DisplayException('There is no free port for a new server right now.');
        }

        $egg = Egg::query()->with('variables')->findOrFail($eggId);
        [$environment] = self::startValues($egg);
        $images = array_values((array) $egg->docker_images);

        $server = app(ServerCreationService::class)->handle([
            'name' => $name,
            'description' => $plan->name.' plan',
            'owner_id' => $owner->id,
            'egg_id' => $egg->id,
            'nest_id' => $egg->nest_id,
            'node_id' => $room['id'],
            'allocation_id' => $port->id,
            'memory' => (int) $plan->memory,
            'swap' => self::SERVER_SWAP,
            'disk' => (int) $plan->disk,
            'io' => 500,
            'cpu' => self::cpuCap($plan),
            'threads' => null,
            'oom_disabled' => true,
            'image' => $images[0] ?? '',
            'startup' => $egg->startup,
            'environment' => $environment,
            'skip_scripts' => false,
            'start_on_completion' => false,
            'database_limit' => (int) $plan->databases,
            'allocation_limit' => (int) $plan->ports,
            'backup_limit' => (int) $plan->backups,
        ]);

        DB::table(self::SERVERS)->updateOrInsert(['server_id' => $server->id], [
            'user_id' => $owner->id,
            'plan_id' => $plan->id,
            'plan_name' => $plan->name,
            'price' => self::priceOf($plan, $currency),
            'currency' => self::currencyOf($plan, $currency),
            'paid_until' => $paidUntil,
            'warned_at' => null,
            'stage' => 0,
            'suspended_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        try {
            // reward days from invites that were waiting for a server
            OrionHostingDeals::useCredit($owner, $server);
        } catch (\Throwable $e) {
            Log::warning('orion-hosting: waiting invite days were not added: '.$e->getMessage());
        }

        return $server;
    }

    /** Puts a server on another plan: the new sizes are applied, files and world stay. */
    public static function applyPlan(Server $server, object $plan, ?string $currency = null): void
    {
        app(BuildModificationService::class)->handle($server, [
            'memory' => (int) $plan->memory, 'swap' => self::SERVER_SWAP, 'io' => 500, 'cpu' => self::cpuCap($plan), 'disk' => (int) $plan->disk,
            'threads' => null, 'oom_disabled' => true, 'allocation_id' => $server->allocation_id,
            'database_limit' => (int) $plan->databases, 'allocation_limit' => (int) $plan->ports, 'backup_limit' => (int) $plan->backups,
        ]);
        DB::table(self::SERVERS)->where('server_id', $server->id)->update([
            'plan_id' => $plan->id, 'plan_name' => $plan->name, 'price' => self::priceOf($plan, $currency), 'currency' => self::currencyOf($plan, $currency), 'updated_at' => now(),
        ]);
    }

    /**
     * Sets until when a server is good, clears the reminder and "not renewed" marks, and lifts a
     * suspension that was there only because it was not renewed.
     */
    public static function setUntil(Server $server, ?Carbon $until): void
    {
        $row = DB::table(self::SERVERS)->where('server_id', $server->id)->first();
        DB::table(self::SERVERS)->where('server_id', $server->id)->update([
            'paid_until' => $until, 'warned_at' => null, 'stage' => 0, 'suspended_at' => null, 'updated_at' => now(),
        ]);
        if ($row !== null && (int) $row->stage === 2 && $server->isSuspended() && ($until === null || $until->isFuture()) && ! OrionHostingWatch::stopped($server)) {
            try {
                app(SuspensionService::class)->toggle($server, 'unsuspend');
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: could not unsuspend server '.$server->id.': '.$e->getMessage());
            }
        }
    }

    /** One server-making at a time, so two people cannot take the last one in stock. */
    public static function oneAtATime(callable $work): mixed
    {
        return Cache::lock('orion-hosting:make', 90)->block(20, $work);
    }

    public static function takeStock(int $planId): void
    {
        DB::table(self::PLANS)->where('id', $planId)->where('stock', '>', 0)->decrement('stock');
    }

    /** Stock went from nothing to something: the people who asked to be told get a mail, once. */
    public static function stockChanged(int $planId, int $before): void
    {
        $plan = self::plan($planId);
        if ($plan === null || $before > 0 || (int) $plan->stock <= 0 || ! $plan->visible) {
            return;
        }
        [$ok] = self::availability($plan);
        if (! $ok) {
            return;
        }
        $rows = DB::table(self::WAITS)->where('plan_id', $planId)->orderBy('id')->limit(200)->get();
        foreach ($rows as $row) {
            $user = User::query()->find($row->user_id);
            if ($user !== null) {
                self::mail($user, $plan->name.' is back in stock', [
                    'You asked us to tell you: the **'.$plan->name.'** plan ('.self::bothPrices($plan).') is back in stock.',
                    'There are only '.(int) $plan->stock.' right now, and they go to whoever is first.',
                ], 'Get it now', url('/my-servers').'?plan='.$plan->id);
            }
        }
        DB::table(self::WAITS)->whereIn('id', $rows->pluck('id')->all())->delete();

        $hook = self::setting('announce_webhook');
        if (str_starts_with($hook, 'https://')) {
            try {
                Http::timeout(5)->post($hook, [
                    'content' => '**'.$plan->name.'** ('.self::bothPrices($plan).((float) $plan->price > 0 ? ' a month' : '').', '.self::size((int) $plan->memory).') is back in stock on '.config('app.name').': '.(int) $plan->stock.' available. '.url('/home').'#plans',
                    'allowed_mentions' => ['parse' => []],
                ]);
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: could not post the stock announcement: '.$e->getMessage());
            }
        }
    }

    // ------------------------------------------------------------------ paying

    /** What a member needs to pay an order: the text, and a UPI code with the amount filled in when a UPI ID is set. */
    public static function payInfo(int $orderId, float $amount, string $currency = 'INR'): array
    {
        $world = $currency === 'USD';
        $out = ['text' => self::setting($world ? 'pay_text_intl' : 'pay_text'), 'amount' => self::money($amount, $currency), 'upi_id' => '', 'upi_link' => '', 'qr' => '', 'methods' => [],
            'online' => OrionHostingPay::online($currency)];
        $plain = number_format($amount, 2, '.', '');

        // The owner's own list of ways to pay. {amount} and {order} in the details are filled in.
        foreach (self::payMethods() as $m) {
            if ($m['who'] !== 'all' && $m['who'] !== ($world ? 'world' : 'home')) {
                continue;
            }
            $details = str_replace(['{amount}', '{order}'], [$plain, (string) $orderId], $m['details']);
            $out['methods'][] = [
                'name' => $m['name'],
                'details' => $details,
                'link' => preg_match('~^https://\S+$~', $details) ? $details : '',
                'qr' => $m['qr'] && $details !== '' ? self::qr($details) : '',
            ];
        }

        // UPI with the amount already in the code: only for prices in rupees, and only when a UPI ID is set.
        $id = trim(self::setting('upi_id'));
        if ($world || $id === '' || ! preg_match('/^[A-Za-z0-9._-]{2,}@[A-Za-z0-9.-]{2,}$/', $id)) {
            return $out;
        }
        $name = trim(self::setting('upi_name')) ?: (string) config('app.name');
        $link = 'upi://pay?pa='.rawurlencode($id).'&pn='.rawurlencode($name).'&am='.$plain.'&cu=INR&tn='.rawurlencode('Order '.$orderId);
        $out['upi_id'] = $id;
        $out['upi_link'] = $link;
        $out['qr'] = self::qr($link);

        return $out;
    }

    /**
     * The ways to pay the owner has listed in the admin page (PayPal, crypto, a bank, anything).
     * Each: name, who sees it (all, home = the home country, world = everyone else), details, qr (show the details as a code).
     */
    public static function payMethods(): array
    {
        $list = json_decode(self::setting('pay_methods'), true);
        $out = [];
        foreach (is_array($list) ? $list : [] as $m) {
            $name = trim((string) ($m['name'] ?? ''));
            if ($name === '' || count($out) >= 12) {
                continue;
            }
            $out[] = [
                'name' => mb_substr($name, 0, 40),
                'who' => in_array($m['who'] ?? '', ['home', 'world'], true) ? $m['who'] : 'all',
                'details' => mb_substr(trim((string) ($m['details'] ?? '')), 0, 300),
                'qr' => ! empty($m['qr']),
            ];
        }

        return $out;
    }

    /** The names of the ways to pay a visitor paying in this currency gets, for the home page. */
    public static function payNames(string $currency): array
    {
        $world = $currency === 'USD';
        $names = [];
        if (! $world && trim(self::setting('upi_id')) !== '') {
            $names[] = 'UPI';
        }
        foreach (self::payMethods() as $m) {
            if ($m['who'] === 'all' || $m['who'] === ($world ? 'world' : 'home')) {
                $names[] = $m['name'];
            }
        }

        return array_values(array_unique($names));
    }

    /** A code to scan, as a picture address for an <img>. '' when it could not be drawn. */
    public static function qr(string $text): string
    {
        try {
            $options = new \chillerlan\QRCode\QROptions([
                'outputType' => \chillerlan\QRCode\Output\QROutputInterface::MARKUP_SVG,
                'eccLevel' => \chillerlan\QRCode\Common\EccLevel::M,
                'addQuietzone' => true,
                'outputBase64' => true,
                'connectPaths' => true,
            ]);

            return (string) (new \chillerlan\QRCode\QRCode($options))->render($text);
        } catch (\Throwable $e) {
            Log::warning('orion-hosting: could not draw a code to scan: '.$e->getMessage());

            return '';
        }
    }

    // ------------------------------------------------------------------ the member's side

    private static function mine(Request $request, string $identifier, bool $shared = false): array
    {
        self::ready();
        $server = Server::query()->where('uuidShort', $identifier)->first();
        // the owner, or (for renewing only) a member it is shared with
        if ($server !== null && (int) $server->owner_id !== (int) $request->user()->id
            && ! ($shared && OrionHostingShare::sharedWith((int) $server->id, (int) $request->user()->id))) {
            $server = null;
        }
        $row = $server ? DB::table(self::SERVERS)->where('server_id', $server->id)->first() : null;
        if ($server === null || $row === null) {
            throw new DisplayException('That server is not on a plan.');
        }

        return [$server, $row];
    }

    public static function limit(User $user): void
    {
        $key = 'orion-hosting:submit:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 8)) {
            throw new DisplayException('That was a lot of tries. Please wait a few minutes and try again.');
        }
        RateLimiter::hit($key, 600);
    }

    /** Everything the "My servers" page shows. */
    public static function show(Request $request): JsonResponse
    {
        self::enter($request);
        $user = $request->user();
        if ((string) $request->query('ref', '') !== '') {
            try {
                OrionHostingDeals::claim($user, (string) $request->query('ref'));      // came through someone's invite link
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: invite link was not written down: '.$e->getMessage());
            }
        }
        $machines = self::machines();
        $waiting = array_map('intval', DB::table(self::WAITS)->where('user_id', $user->id)->pluck('plan_id')->all());
        $plans = [];
        $byId = [];
        foreach (self::plans() as $plan) {
            $byId[(int) $plan->id] = $plan;
            [$ok, $label, $why] = self::availability($plan, $user, $machines);
            $custom = self::customInfo($plan);
            $plans[] = [
                'id' => (int) $plan->id,
                'name' => $plan->name,
                'kind' => $plan->kind,
                'free' => (float) $plan->price <= 0,
                'price' => ($custom ? 'From ' : '').self::money($plan),
                'custom' => $custom,
                'cpu' => $plan->kind === 'vps' ? (int) $plan->cpu : self::cpuShown($plan),
                'cores' => OrionHostingVps::cores($plan),
                'memory' => self::size((int) $plan->memory),
                'disk' => self::size((int) $plan->disk),
                'ports' => (int) $plan->ports,
                'backups' => (int) $plan->backups,
                'databases' => (int) $plan->databases,
                'blurb' => $plan->blurb,
                'featured' => (bool) $plan->featured,
                'sleeps' => self::on('sleep_on') && ! in_array($plan->kind, ['bot', 'vps'], true) && (bool) ($plan->sleeps ?? false),
                'available' => $ok,
                // members never see how many are left (owner's choice, 2026-12-09): "3 left" goes out as "In stock"
                'label' => $label === 'Out of stock' ? 'Sold out' : (preg_match('/^\d+ left$/', $label) ? 'In stock' : $label),
                'why' => $why,
                'out' => $label === 'Out of stock',
                'waiting' => in_array((int) $plan->id, $waiting, true),
            ];
        }
        $types = [];
        foreach (['minecraft', 'bot'] as $kind) {
            $types[$kind] = [];
            foreach (self::types($kind) as $id => $name) {
                $types[$kind][] = ['id' => $id, 'name' => self::typeLabel($name), 'setup' => self::setupOf((int) $id)];
            }
        }

        $orders = [];
        $pendingFor = [];
        foreach (DB::table(self::ORDERS)->where('user_id', $user->id)->orderByDesc('id')->limit(12)->get() as $o) {
            if ($o->status === 'pending' && $o->target_server_id) {
                $pendingFor[(int) $o->target_server_id] = (int) $o->id;
            }
            $orders[] = [
                'id' => (int) $o->id,
                'type' => $o->type,
                'vps' => OrionHostingVps::isOrder($o),
                'plan' => $o->plan_name,
                'price' => self::money((float) $o->price, (string) $o->currency),
                'months' => max(1, (int) ($o->months ?? 1)),
                'coupon' => (string) ($o->coupon ?? ''),
                'full' => (float) ($o->full_price ?? 0) > (float) $o->price ? self::money((float) $o->full_price, (string) $o->currency) : '',
                'name' => $o->server_name,
                'status' => $o->status,
                'note' => $o->admin_note,
                'pay_ref' => $o->pay_ref,
                'placed' => Carbon::parse($o->created_at)->diffForHumans(),
                'free' => (float) $o->price <= 0,
                'pay' => $o->status === 'pending' && (float) $o->price > 0 ? self::payInfo((int) $o->id, (float) $o->price, (string) $o->currency) : null,
            ];
        }

        $window = self::days('renew_window');
        $mine = [];
        foreach (DB::table(self::SERVERS)->where('user_id', $user->id)->get() as $row) {
            $server = Server::query()->find($row->server_id);
            if ($server === null) {
                continue;
            }
            $until = $row->paid_until ? Carbon::parse($row->paid_until) : null;
            $state = 'ok';
            $line = $until ? 'Good until '.$until->format('j M Y, H:i') : 'Renewing is off for this server: it has no end date.';
            $canRenew = false;
            if ($until !== null) {
                if ((int) $row->stage === 2) {
                    $state = 'suspended';
                    $gone = Carbon::parse($row->suspended_at ?? $row->paid_until)->addDays(self::days('delete_days', 0));
                    $line = (float) $row->price <= 0
                        ? 'Suspended: not renewed. It is deleted on '.$gone->format('j M Y, H:i').' unless you renew.'
                        : 'Suspended: not renewed. Your files are kept. Renew to bring it back.';
                    $canRenew = true;
                } elseif ($until->isPast()) {
                    $state = 'due';
                    $line = 'Ended '.$until->format('j M Y, H:i').'. Renew now.';
                    $canRenew = true;
                } elseif ($until->lte(now()->addDays($window))) {
                    $state = 'due';
                    $line = 'Ends '.$until->diffForHumans().' ('.$until->format('j M, H:i').'). Renew to keep it.';
                    $canRenew = true;
                } else {
                    $line .= '. You can renew from '.$until->copy()->subDays($window)->format('j M').'.';
                }
            }
            $upgrades = [];
            $current = $byId[(int) $row->plan_id] ?? null;
            foreach ($byId as $plan) {
                if ((float) $plan->price > 0 && (int) $plan->id !== (int) $row->plan_id && (int) $plan->memory > (int) $server->memory && self::customOf($plan) === null
                    && $plan->kind !== 'vps' && ($current === null || $plan->kind === $current->kind) && self::fitsUpgrade($server, $plan, $machines)) {
                    $upgrades[] = ['id' => (int) $plan->id, 'name' => $plan->name, 'price' => self::money($plan, (float) $row->price > 0 ? (string) $row->currency : self::$currency), 'memory' => self::size((int) $plan->memory)];
                }
            }
            $held = isset($pendingFor[(int) $server->id]);
            $mine[] = [
                'identifier' => $server->uuidShort,
                'name' => $server->name,
                'plan' => $row->plan_name,
                'price' => self::money((float) $row->price, (string) $row->currency),
                'free' => (float) $row->price <= 0,
                'state' => $state,
                'line' => $line,
                'can_renew' => $canRenew && ! $held,
                'order_waiting' => $pendingFor[(int) $server->id] ?? null,
                'upgrades' => $held || ! self::on('orders_open') ? [] : $upgrades,
                'sleep' => $state === 'suspended' ? '' : OrionHostingSleep::stateOf($row, $byId),
                'shares' => OrionHostingShare::count((int) $server->id),
            ];
        }

        return new JsonResponse([
            'plans' => $plans,
            'types' => $types,
            'orders' => $orders,
            'servers' => $mine,
            'vps' => OrionHostingVps::mine($user),
            // servers of this member that are not on a plan (made by hand in the panel): shown, never renewed
            'others' => Server::query()->where('owner_id', $user->id)
                ->whereNotIn('id', DB::table(self::SERVERS)->pluck('server_id')->all())->orderBy('name')->get()
                ->map(fn (Server $s) => ['identifier' => $s->uuidShort, 'name' => $s->name, 'suspended' => $s->isSuspended(), 'shares' => OrionHostingShare::count((int) $s->id)])->values()->all(),
            'shared' => OrionHostingShare::list($user, $byId, $pendingFor),
            'vps_os' => OrionHostingVps::systems(),
            'vps_free_os' => OrionHostingCloud::makesFree() ? array_keys(OrionHostingCloud::SYSTEMS) : OrionHostingVps::systems(),      // 2.4.1
            'pay_text' => self::setting(self::$currency === 'USD' ? 'pay_text_intl' : 'pay_text'),
            'currency' => self::$currency,
            'discord_url' => self::setting('discord_url'),
            'free_days' => self::days('free_days'),
            'paid_days' => self::days('paid_days'),
            'delete_days' => self::days('delete_days', 0),
            'vps_auto' => OrionHostingCloud::approvesFree(),      // 2.4: free VPS requests approved at once
            'account' => ['id' => (int) $request->user()->id, 'name' => (string) $request->user()->username, 'email' => (string) $request->user()->email],
            'needs' => self::missingLinks($request->user()),
            'sleep_wake' => self::on('sleep_wake'),
            'periods' => array_map(fn ($months, $percent) => ['months' => $months, 'percent' => $percent], array_keys(OrionHostingDeals::periods()), array_values(OrionHostingDeals::periods())),
            'codes' => DB::table(OrionHostingDeals::COUPONS)->where('active', 1)->exists(),
            'invite' => OrionHostingDeals::inviteInfo($request->user()),
            'offers' => OrionHostingCare::offers($user),
            'tickets_on' => self::on('tickets_on'),
            'tickets' => self::on('tickets_on') ? OrionHostingTickets::mine($user) : [],
        ]);
    }

    private const LINKS = ['discord' => 'Discord', 'google' => 'Google'];

    /** Is this way of logging in switched on in the panel (Admin -> Settings)? */
    public static function linkOn(string $provider): bool
    {
        return (bool) config('panel.auth.'.$provider.'_enabled')
            && (string) config('panel.auth.'.$provider.'_client_id') !== ''
            && (string) config('panel.auth.'.$provider.'_client_secret') !== '';
    }

    /**
     * The accounts a member still has to connect before a free server: [['provider', 'name', 'url'], ...].
     * One Discord or Google account can be connected to one member only, so this is what stops
     * one person from collecting free servers with many sign-ups.
     */
    public static function missingLinks(User $user): array
    {
        $missing = [];
        $have = DB::table('social_logins')->where('user_id', $user->id)->pluck('provider')->all();
        foreach (self::LINKS as $provider => $name) {
            if (self::on('free_needs_'.$provider) && self::linkOn($provider) && ! in_array($provider, $have, true)) {
                $missing[] = ['provider' => $provider, 'name' => $name, 'url' => '/auth/login/'.$provider];
            }
        }

        return $missing;
    }

    /** "Create" (free plan: the server is made now) or "Order" (paid plan: waits for the owner). */
    public static function submit(Request $request): JsonResponse
    {
        self::ready();
        self::enter($request);
        $user = $request->user();
        $plan = self::plan((int) $request->input('plan'));
        if ($plan === null || ! $plan->visible) {
            throw new DisplayException('That plan does not exist any more. Reload the page and pick again.');
        }
        $name = trim((string) $request->input('name'));
        if (mb_strlen($name) < 3 || mb_strlen($name) > 40 || ! preg_match('/^[\pL\pN][\pL\pN _.\'-]*$/u', $name)) {
            throw new DisplayException('Give the server a name of 3 to 40 letters or numbers (spaces, dots and dashes are fine).');
        }
        // "pick your size": from here on the plan is the picked size, with its own price
        $plan = self::sized($plan, self::specFrom($request));
        if ($plan->kind === 'vps') {
            self::limit($user);

            return OrionHostingVps::order($request, $user, $plan, $name, self::$currency);
        }
        $eggId = (int) $request->input('type');
        if (! array_key_exists($eggId, self::types((string) $plan->kind))) {
            throw new DisplayException('Pick a server type from the list.');
        }
        $free = (float) $plan->price <= 0;
        self::limit($user);

        if (! $free) {
            [$ok, , $why] = self::availability($plan, $user);
            if (! $ok) {
                throw new DisplayException($why);
            }
            $id = self::placeOrder($user, $plan, 'new', $eggId, $name, null, (string) $request->input('note'), self::$currency, OrionHostingDeals::fromRequest($request));

            return new JsonResponse(['ordered' => true, 'order' => $id]);
        }

        $missing = array_column(self::missingLinks($user), 'name');
        if ($missing !== []) {
            throw new DisplayException('Connect your '.implode(' and ', $missing).' account first. A free server needs it, so everyone gets a fair share.');
        }
        $days = self::days('free_days');
        $server = self::oneAtATime(function () use ($user, $plan, $eggId, $name, $days) {
            $fresh = self::plan((int) $plan->id);
            [$ok, , $why] = self::availability($fresh, $user);
            if (! $ok) {
                throw new DisplayException($why);
            }
            $server = self::makeServer($user, $fresh, $eggId, $name, now()->addDays($days));
            self::takeStock((int) $fresh->id);

            return $server;
        });
        $left = (int) (self::plan((int) $plan->id)->stock ?? 0);
        self::tellOwner('**Free server made**: '.$user->username.' took '.$plan->name.' ("'.$name.'"). Stock left on that plan: '.$left.'.');
        self::mail($user, 'Your server "'.$name.'" is ready', [
            'Your free server **'.$name.'** ('.$plan->name.', '.self::size((int) $plan->memory).' memory) has been created. It needs a minute or two to set itself up.',
            '**It stays free as long as you renew it.** Open "My servers" on our website and press Renew once every '.$days.' days. You get a mail before it runs out.',
            'A server that is not renewed is suspended, and deleted '.self::days('delete_days', 0).' days after that.',
        ], 'Open my server', url('/server/'.$server->uuidShort));
        try {
            OrionHostingDeals::count($user, false);      // someone invited this member: their reward
        } catch (\Throwable $e) {
            Log::warning('orion-hosting: invite reward failed: '.$e->getMessage());
        }

        return new JsonResponse(['created' => true, 'identifier' => $server->uuidShort, 'name' => $server->name]);
    }

    /** Writes an order down, tells the owner, and mails the member what to pay and how. */
    public static function placeOrder(User $user, object $plan, string $type, int $eggId, string $name, ?int $serverId, string $note = '', string $currency = 'INR', array $extra = [], ?string $what = null): int
    {
        // longer periods and coupon codes (OrionHostingDeals.php): the amount can be less than months x the monthly price
        $deal = OrionHostingDeals::quote($user, $plan, $currency, (int) ($extra['months'] ?? 1), (string) ($extra['coupon'] ?? ''));
        $extra = ['months' => $deal['months'], 'coupon' => $deal['coupon'], 'full_price' => $deal['full']] + $extra;
        if (isset($plan->spec)) {
            $extra['spec'] = $plan->spec;      // a "pick your size" plan: the size goes with the order
        }
        $amount = $deal['amount'];
        $currency = $deal['currency'];
        $price = self::money($amount, $currency);
        $with = ($deal['months'] > 1 ? ', '.OrionHostingDeals::monthsText($deal['months']) : '').($deal['coupon'] !== '' ? ', code '.$deal['coupon'] : '');
        $id = DB::table(self::ORDERS)->insertGetId($extra + [
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'plan_name' => $plan->name,
            'price' => $amount,
            'currency' => $currency,
            'country' => self::$country,
            'egg_id' => $eggId,
            'server_name' => $name,
            'status' => 'pending',
            'type' => $type,
            'target_server_id' => $serverId,
            'note' => mb_substr(trim($note), 0, 300),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $what ??= ['new' => 'a new server named "'.$name.'"', 'renew' => 'renewing "'.$name.'"', 'upgrade' => 'upgrading "'.$name.'" to '.$plan->name][$type];
        self::tellOwner('**New order #'.$id.'** from '.$user->username.' ('.$user->email.(self::$country !== '' ? ', country '.self::$country : '').'): '.$plan->name.' ('.$price.$with.') for '.$what.'. Paid online, it finishes by itself; otherwise approve or reject it in the admin page under Hosting.');
        $pay = self::payInfo($id, $amount, $currency);
        $ways = [];
        foreach ($pay['methods'] as $m) {
            $ways[] = '**'.$m['name'].':** '.$m['details'];
        }
        self::mail($user, 'Order #'.$id.' received', array_values(array_filter([
            'We got your order for '.$what.'.',
            '**Order:** #'.$id.'  ',
            '**Plan:** '.$plan->name.'  ',
            '**To pay:** '.$price.' for '.(self::days('paid_days') * $deal['months']).' days'.($deal['lines'] !== [] ? ' ('.implode(', ', $deal['lines']).')' : ''),
            $pay['upi_id'] !== '' ? '**UPI:** '.$pay['upi_id'].' (write "Order '.$id.'" in the note). The page also shows a code to scan.' : null,
            ...$ways,
            $pay['text'],
            in_array(true, $pay['online'], true)
                ? 'Quickest: open "My servers" on our website and press '.($pay['online']['razorpay'] ? '"Pay now" (UPI, card, netbanking)'.($pay['online']['crypto'] ? ' or ' : '') : '').($pay['online']['crypto'] ? '"Pay with crypto"' : '').'. It is switched on by itself the moment the payment goes through.'
                : 'After paying, open "My servers" on our website and type in the payment number, so we can match it faster.',
        ])), 'Open my order', url('/my-servers'));

        return $id;
    }

    /**
     * POST /servers/{id}/delete {name}: the owner deletes their own server on a plan, at once, with its files.
     * They type the server's name to confirm. Only servers on a plan (never one made by hand).
     * Its place goes back into the plan's stock (when "return_stock" is on). No refund for paid days left.
     */
    public static function destroy(Request $request, string $identifier): JsonResponse
    {
        [$server, $row] = self::mine($request, $identifier);
        $user = $request->user();
        $typed = mb_strtolower(trim((string) $request->input('name', '')));
        if ($typed === '' || $typed !== mb_strtolower(trim((string) $server->name))) {
            throw new DisplayException('Type the server\'s name exactly as it is shown to delete it.');
        }
        if (! Cache::add('orion-hosting:deleting:'.$server->id, 1, 120)) {
            throw new DisplayException('It is being deleted already.');
        }
        $name = (string) $server->name;
        $free = (float) $row->price <= 0;
        try {
            app(ServerDeletionService::class)->handle($server);
        } catch (\Throwable $e) {
            Cache::forget('orion-hosting:deleting:'.$server->id);
            Log::warning('orion-hosting: member delete of "'.$name.'" failed: '.$e->getMessage());
            throw new DisplayException('The machine it is on did not answer, so nothing was deleted. Try again in a few minutes.');
        }
        DB::table(self::SERVERS)->where('server_id', $row->server_id)->delete();     // the deleted event does this too
        $back = '';
        if (self::on('return_stock') && ($plan = self::plan((int) $row->plan_id)) !== null) {
            DB::table(self::PLANS)->where('id', $plan->id)->increment('stock');
            $back = ' Its place went back into the stock of '.$plan->name.'.';
            self::stockChanged((int) $plan->id, (int) $plan->stock);
        }
        self::mail($user, '"'.$name.'" was deleted', [
            'You deleted your server **'.$name.'** ('.$row->plan_name.'), with its files.',
            $free ? 'You can make a new free server whenever there is stock.' : 'Days that were left on it are not paid back.',
        ], 'Open My servers', url('/my-servers'));
        self::tellOwner('"'.$name.'" ('.$row->plan_name.', '.$user->username.') was deleted by its owner.'.$back);
        Log::info('orion-hosting: "'.$name.'" deleted by its owner '.$user->username.'.');

        return new JsonResponse(['ok' => true, 'name' => $name]);
    }

    /** "Renew": a free server gets its next days at once; a paid one places a renewal order. */
    public static function renew(Request $request, string $identifier): JsonResponse
    {
        [$server, $row] = self::mine($request, $identifier, true);
        $user = $request->user();
        if ($row->paid_until === null) {
            throw new DisplayException('This server has no end date, so there is nothing to renew.');
        }
        if (OrionHostingWatch::stopped($server)) {
            throw new DisplayException('This server was stopped for breaking the rules (mining or full CPU), so it cannot be renewed. Open a ticket if you think this is a mistake.');
        }
        self::limit($user);
        $until = Carbon::parse($row->paid_until);
        $window = self::days('renew_window');
        if ((int) $row->stage !== 2 && $until->gt(now()->addDays($window))) {
            throw new DisplayException('It is too early. You can renew from '.$until->copy()->subDays($window)->format('j M').' on.');
        }

        if ((float) $row->price <= 0) {
            $days = self::days('free_days');
            $new = now()->addDays($days);
            self::setUntil($server, $new);
            // the mail goes to the owner, also when a member it is shared with pressed Renew
            $owner = (int) $server->owner_id === (int) $user->id ? $user : (User::query()->find($server->owner_id) ?? $user);
            self::mail($owner, '"'.$server->name.'" renewed until '.$new->format('j M Y'), [
                'Your free server **'.$server->name.'** is renewed'.($owner->id !== $user->id ? ' by **'.$user->username.'**' : '').'.',
                '**Good until:** '.$new->format('j M Y, H:i').'  ',
                '**Cost:** Free',
                'Renew again within '.$days.' days to keep it.',
            ], 'Open my server', url('/server/'.$server->uuidShort));

            return new JsonResponse(['renewed' => true, 'until' => $new->format('j M Y, H:i')]);
        }

        if (DB::table(self::ORDERS)->where('target_server_id', $server->id)->where('status', 'pending')->exists()) {
            throw new DisplayException('There is already an order waiting for this server.');
        }
        // A server is renewed in the currency it was bought in, at the plan's price of today.
        $plan = self::plan((int) $row->plan_id) ?? (object) ['id' => $row->plan_id, 'name' => $row->plan_name, 'price' => $row->price, 'price_usd' => $row->price];
        // "pick your size": renewed at the size the server has. The server's CPU limit is the picked
        // number times CPU_BOOST, so it is turned back first: before 2.13.1 a renewal was priced
        // (and named) at one and a half times the CPU the member had picked.
        $plan = self::sized($plan, [(int) $server->memory, (int) $server->disk, (int) round((int) $server->cpu / self::CPU_BOOST)], false);
        self::enter($request);
        $id = self::placeOrder($user, $plan, 'renew', (int) $server->egg_id, (string) $server->name, (int) $server->id, '', (string) $row->currency, OrionHostingDeals::fromRequest($request));

        return new JsonResponse(['ordered' => true, 'order' => $id]);
    }

    /** "Upgrade": places an order to move a server to a bigger paid plan. */
    public static function upgrade(Request $request, string $identifier): JsonResponse
    {
        [$server, $row] = self::mine($request, $identifier);
        $user = $request->user();
        $plan = self::plan((int) $request->input('plan'));
        if ($plan === null || ! $plan->visible || $plan->kind === 'vps' || (float) $plan->price <= 0 || (int) $plan->id === (int) $row->plan_id || (int) $plan->memory <= (int) $server->memory || self::customOf($plan) !== null) {
            throw new DisplayException('Pick a bigger paid plan to upgrade to.');
        }
        if (! self::on('orders_open')) {
            throw new DisplayException('Orders are closed for the moment.');
        }
        if (! self::fitsUpgrade($server, $plan)) {
            throw new DisplayException('Our machine does not have room for that size right now.');
        }
        if (DB::table(self::ORDERS)->where('target_server_id', $server->id)->where('status', 'pending')->exists()) {
            throw new DisplayException('There is already an order waiting for this server.');
        }
        self::limit($user);
        self::enter($request);
        // A free server has no currency of its own yet: the visitor's is used. A paid one keeps its own.
        $id = self::placeOrder($user, $plan, 'upgrade', (int) $server->egg_id, (string) $server->name, (int) $server->id, '', (float) $row->price > 0 ? (string) $row->currency : self::$currency, OrionHostingDeals::fromRequest($request));

        return new JsonResponse(['ordered' => true, 'order' => $id]);
    }

    /** The member typed in the number of their payment. */
    public static function paid(Request $request, int $order): JsonResponse
    {
        self::ready();
        $ref = trim((string) $request->input('ref'));
        if (! preg_match('/^[A-Za-z0-9 ._:\/-]{6,110}$/', $ref)) {
            throw new DisplayException('Type the payment number: the UTR, transaction ID or transaction hash from where you paid (at least 6 letters or digits).');
        }
        self::limit($request->user());
        $done = DB::table(self::ORDERS)->where('id', $order)->where('user_id', $request->user()->id)->where('status', 'pending')->where('price', '>', 0)
            ->update(['pay_ref' => $ref, 'updated_at' => now()]);
        if (! $done) {
            throw new DisplayException('That order is no longer waiting.');
        }
        self::tellOwner('**Order #'.$order.'**: '.$request->user()->username.' says it is paid. Payment number: `'.$ref.'`. Check your UPI app, then approve it under Admin -> Hosting.');

        return new JsonResponse(['saved' => true]);
    }

    public static function cancel(Request $request, int $order): JsonResponse
    {
        self::ready();
        $done = DB::table(self::ORDERS)->where('id', $order)->where('user_id', $request->user()->id)->where('status', 'pending')
            ->update(['status' => 'cancelled', 'handled_at' => now(), 'updated_at' => now()]);
        if (! $done) {
            throw new DisplayException('That order can no longer be cancelled.');
        }
        self::tellOwner('Order #'.$order.' was cancelled by '.$request->user()->username.'.');

        return new JsonResponse(['cancelled' => true]);
    }

    /** "Tell me when it is back": on or off for one plan. */
    public static function wait(Request $request, int $planId): JsonResponse
    {
        self::ready();
        $plan = self::plan($planId);
        if ($plan === null || ! $plan->visible) {
            throw new DisplayException('That plan does not exist any more.');
        }
        $where = ['user_id' => $request->user()->id, 'plan_id' => $planId];
        if (DB::table(self::WAITS)->where($where)->exists()) {
            DB::table(self::WAITS)->where($where)->delete();

            return new JsonResponse(['waiting' => false]);
        }
        if (DB::table(self::WAITS)->where('user_id', $request->user()->id)->count() >= 10) {
            throw new DisplayException('You are already waiting for a lot of plans.');
        }
        DB::table(self::WAITS)->insert($where + ['created_at' => now()]);

        return new JsonResponse(['waiting' => true]);
    }

    // ------------------------------------------------------------------ renewing: reminders, suspending, deleting

    /**
     * Runs every 15 minutes (see hooks/boot.php). For every server with an end date:
     *   a few days before the end   one reminder mail
     *   at the end                  suspended, with a mail that says when it will be deleted
     *   delete_days later           FREE servers only: deleted (its place goes back into the plan's stock),
     *                               with a mail. A paid server is never deleted here: it stays suspended.
     * A server with an order waiting for it is left alone until the owner has handled the order.
     * With the switch "expire_on" off, nothing is suspended or deleted: the owner only gets a line.
     */
    public static function lifecycle(): void
    {
        self::ready();
        try {
            OrionHostingDeals::sweepRoles();      // once an hour: the Discord customer role is taken from members with nothing paid left
        } catch (\Throwable $e) {
            Log::warning('orion-hosting: customer role check failed: '.$e->getMessage());
        }
        $deleteDays = self::days('delete_days', 0);
        try {
            OrionHostingVps::lifecycle();
        } catch (\Throwable $e) {
            Log::warning('orion-hosting: VPS check failed: '.$e->getMessage());
        }

        // An order nobody paid for does not wait forever (it would also keep a server from running out).
        foreach (DB::table(self::ORDERS)->where('status', 'pending')->where(fn ($q) => $q->whereNull('pay_ref')->orWhere('pay_ref', ''))->where('created_at', '<', now()->subDays(self::ORDER_DAYS))->get() as $old) {
            try {
                DB::table(self::ORDERS)->where('id', $old->id)->where('status', 'pending')
                    ->update(['status' => 'cancelled', 'admin_note' => 'Not paid within '.self::ORDER_DAYS.' days.', 'handled_at' => now(), 'updated_at' => now()]);
                if (($buyer = User::query()->find($old->user_id)) !== null) {
                    self::mail($buyer, 'Order #'.$old->id.' was cancelled', [
                        'Your order #'.$old->id.' ('.$old->plan_name.', '.self::money((float) $old->price, (string) $old->currency).') was not paid within '.self::ORDER_DAYS.' days, so it has been cancelled. Nothing was charged.',
                        'Still want it? Place the order again any time.',
                    ], 'Open My servers', url('/my-servers'));
                }
                self::tellOwner('Order #'.$old->id.' ('.$old->plan_name.') was cancelled by itself: no payment number in '.self::ORDER_DAYS.' days.');
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: could not cancel old order '.$old->id.': '.$e->getMessage());
            }
        }

        foreach (DB::table(self::SERVERS)->whereNotNull('paid_until')->get() as $row) {
            try {
                $server = Server::query()->find($row->server_id);
                if ($server === null) {
                    DB::table(self::SERVERS)->where('server_id', $row->server_id)->delete();

                    continue;
                }
                $owner = User::query()->find($row->user_id);
                $who = $owner ? $owner->username : 'someone';
                $until = Carbon::parse($row->paid_until);
                $free = (float) $row->price <= 0;
                $how = $free
                    ? 'Open "My servers" on our website and press Renew. It is free.'
                    : 'Open "My servers" on our website and press Renew to place the order for the next '.self::days('paid_days').' days ('.self::money((float) $row->price, (string) $row->currency).').';

                if ($until->isFuture()) {
                    $remindAt = $until->copy()->subDays(min(self::days('renew_window'), $free ? 2 : 3));
                    if ((int) $row->stage === 0 && $remindAt->isPast()) {
                        DB::table(self::SERVERS)->where('server_id', $row->server_id)->update(['stage' => 1]);
                        if ($owner) {
                            OrionHostingWatch::alert($owner, 'Renew "'.$server->name.'" before '.$until->format('j M'), [
                                'Your server **'.$server->name.'** ('.$row->plan_name.') runs out on **'.$until->format('j M Y, H:i').'**.',
                                $how,
                                $free
                                    ? 'If it is not renewed it is suspended, and deleted '.$deleteDays.' days after that.'
                                    : 'If it is not renewed it is suspended until you renew. It is not deleted: your files are kept.',
                            ], 'Renew now', url('/my-servers'));
                        }
                    }

                    continue;
                }

                $waiting = DB::table(self::ORDERS)->where('target_server_id', $server->id)->where('status', 'pending')->value('id');
                if ($waiting !== null || ! self::on('expire_on')) {
                    if ($row->warned_at === null) {
                        DB::table(self::SERVERS)->where('server_id', $row->server_id)->update(['warned_at' => now()]);
                        self::tellOwner('**Time ended**: "'.$server->name.'" ('.$row->plan_name.', '.$who.') ran out on '.$until->format('j M Y').'. '
                            .($waiting !== null ? 'Order #'.$waiting.' is waiting for it, so it is left running: approve or reject that order.' : 'Nothing is suspended by itself (that is switched off): extend or suspend it under Admin -> Hosting.'));
                    }

                    continue;
                }

                if ((int) $row->stage < 2) {
                    if (! $server->isSuspended()) {
                        app(SuspensionService::class)->toggle($server, 'suspend');
                    }
                    DB::table(self::SERVERS)->where('server_id', $row->server_id)->update(['stage' => 2, 'suspended_at' => now()]);
                    $gone = now()->addDays($deleteDays);
                    if ($owner) {
                        OrionHostingWatch::alert($owner, '"'.$server->name.'" is suspended'.($free ? ': renew by '.$gone->format('j M, H:i') : ': renew to bring it back'), [
                            'Your server **'.$server->name.'** ('.$row->plan_name.') was not renewed, so it is suspended. It is stopped and cannot be started.',
                            $free
                                ? '**It will be deleted on '.$gone->format('j M Y, H:i').'**, with its files and world, unless you renew before then.'
                                : '**Nothing is deleted.** Your files and world are kept, and the server stays suspended until you renew.',
                            $how.' The server comes back '.($free ? 'at once.' : 'as soon as we confirmed the payment.'),
                        ], 'Renew now', url('/my-servers'));
                    }
                    self::tellOwner('"'.$server->name.'" ('.$row->plan_name.', '.$who.') was not renewed and is suspended. '
                        .($free ? 'It is deleted on '.$gone->format('j M, H:i').' if nothing happens.' : 'Paid servers are not deleted by themselves: it stays suspended (and keeps its place on the machine) until it is renewed or you delete it in Admin -> Servers.'));

                    continue;
                }

                // Only free servers are deleted. A paid one stays suspended with its files until it is renewed.
                if (! $free) {
                    continue;
                }

                $since = Carbon::parse($row->suspended_at ?? $row->paid_until);
                if ($since->copy()->addDays($deleteDays)->isPast()) {
                    $name = (string) $server->name;
                    app(ServerDeletionService::class)->handle($server);
                    DB::table(self::SERVERS)->where('server_id', $row->server_id)->delete();
                    $back = '';
                    if (self::on('return_stock') && ($plan = self::plan((int) $row->plan_id)) !== null) {
                        DB::table(self::PLANS)->where('id', $plan->id)->increment('stock');
                        $back = ' Its place went back into the stock of '.$plan->name.'.';
                        self::stockChanged((int) $plan->id, (int) $plan->stock);
                    }
                    if ($owner) {
                        OrionHostingWatch::alert($owner, '"'.$name.'" was deleted', [
                            'Your server **'.$name.'** ('.$row->plan_name.') was suspended for '.$deleteDays.' days without being renewed, so it has been deleted, with its files.',
                            'You are welcome to start a new one whenever there is stock.',
                        ], 'See the plans', url('/my-servers'));
                    }
                    self::tellOwner('"'.$name.'" ('.$row->plan_name.', '.$who.') was deleted: suspended for '.$deleteDays.' days without a renewal.'.$back);
                }
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: renew check failed for server '.$row->server_id.': '.$e->getMessage());
            }
        }
    }

    // ------------------------------------------------------------------ status

    /** What a machine says about itself right now. Asked at most once a minute. */
    public static function live(Node $node, bool $fresh = false): array
    {
        $key = 'orion-hosting:live:'.$node->id;
        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, 60, function () use ($node) {
            $out = ['ok' => false, 'cpu' => 0, 'memory' => 0, 'disk' => 0, 'running' => 0, 'servers' => 0, 'uptime' => 0, 'at' => time()];
            try {
                $data = app(DaemonMonitoringRepository::class)->setNode($node)->getSystemMonitoring(4);
                $out['ok'] = true;
                $out['cpu'] = (int) round((float) ($data['cpu']['usage_percent'] ?? 0));
                $out['memory'] = (int) round((float) ($data['memory']['usage_percent'] ?? 0));
                $out['disk'] = (int) round((float) ($data['disk']['usage_percent'] ?? 0));
                $out['uptime'] = (int) ($data['runtime']['uptime_seconds'] ?? 0);
            } catch (\Throwable $e) {
                return $out;
            }
            try {
                $list = app(DaemonServerStatusRepository::class)->setNode($node)->getAllServerStatus();
                $out['servers'] = count($list);
                foreach ($list as $one) {
                    if (($one['state'] ?? '') === 'running') {
                        $out['running']++;
                    }
                }
            } catch (\Throwable $e) {
                // the machine answered, only the list of servers did not come
            }

            return $out;
        });
    }

    /**
     * What the watcher on another server (Uptime Kuma on the small status server) saw: it checks the
     * website and the machine from the outside every minute. Returns ['panel' => [up, day], 'engine' => ...]
     * or [] when it cannot be read. "day" is the share of the last 24 hours that was good, 0 to 1.
     */
    public static function outside(): array
    {
        $api = OrionHostingWatch::swap(self::setting('outside_api'));
        if (! str_starts_with($api, 'https://')) {
            return [];
        }

        return Cache::remember('orion-hosting:outside', 60, function () use ($api) {
            try {
                $data = Http::timeout(4)->acceptJson()->get($api)->json();
                $out = [];
                foreach (['panel' => self::setting('outside_panel'), 'engine' => self::setting('outside_engine')] as $name => $id) {
                    $beats = $data['heartbeatList'][$id] ?? null;
                    if (! is_array($beats) || $beats === []) {
                        continue;
                    }
                    $last = end($beats);
                    $out[$name] = ['up' => (int) ($last['status'] ?? 0) === 1, 'day' => isset($data['uptimeList'][$id.'_24']) ? (float) $data['uptimeList'][$id.'_24'] : null];
                }

                return $out;
            } catch (\Throwable $e) {
                return [];
            }
        });
    }

    /** Runs every five minutes (see hooks/boot.php): notes for each machine whether it answered. */
    public static function sample(): void
    {
        self::ready();
        OrionHostingWatch::syncFallback();      // version 2.6
        $now = now();
        foreach (Node::query()->get() as $node) {
            $live = self::live($node, true);
            DB::table(self::SAMPLES)->insert([
                'node_id' => $node->id, 'at' => $now, 'ok' => $live['ok'], 'cpu' => min(255, $live['cpu']),
                'memory' => min(255, $live['memory']), 'disk' => min(255, $live['disk']), 'running' => $live['running'],
            ]);
            try {
                OrionHostingCare::machineWarn($node, $live);      // disk nearly full, memory high: a Discord line
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: machine warning failed: '.$e->getMessage());
            }
            // Tell the owner when a machine goes quiet and when it is back (once each, not every five minutes).
            $flag = 'orion-hosting:down:'.$node->id;
            if (! $live['ok'] && ! Cache::has($flag)) {
                $earlier = DB::table(self::SAMPLES)->where('node_id', $node->id)->orderByDesc('id')->skip(1)->first();
                if ($earlier !== null && ! $earlier->ok) {
                    Cache::forever($flag, time());
                    self::tellOwner('**Machine "'.$node->name.'" is not answering** (two checks in a row). Servers on it may be down.');
                }
            } elseif ($live['ok'] && Cache::has($flag)) {
                Cache::forget($flag);
                self::tellOwner('Machine "'.$node->name.'" is answering again.');
            }
        }
        if ((int) $now->format('i') < 5 && (int) $now->format('G') === 3) {
            DB::table(self::SAMPLES)->where('at', '<', $now->copy()->subDays(95))->delete();
        }
    }

    /**
     * Per machine, for each of the last $days days: how many checks there were and how many were good.
     * Returns [nodeId => [ 'Y-m-d' => [good, all] ]].
     */
    public static function history(int $days = 30): array
    {
        self::ready();
        $rows = DB::table(self::SAMPLES)->where('at', '>=', now()->subDays($days)->startOfDay())
            ->selectRaw('node_id, DATE(at) as day, SUM(ok) as good, COUNT(*) as total')
            ->groupBy('node_id', 'day')->get();
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->node_id][(string) $row->day] = [(int) $row->good, (int) $row->total];
        }

        return $out;
    }

    /** Notes the owner wrote for the status page. Running ones first; with $days also the ones that ended lately. */
    public static function notes(int $days = 0): array
    {
        self::ready();
        $query = DB::table(self::NOTES)->orderByRaw('ended_at IS NOT NULL')->orderByDesc('id');
        if ($days > 0) {
            $query->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', now()->subDays($days)));
        } else {
            $query->whereNull('ended_at');
        }

        return $query->limit(30)->get()->all();
    }

    // ------------------------------------------------------------------ small things

    /** A mail to a member. A mail that cannot be sent never stops the thing it reports on. */
    public static function mail(User $user, string $subject, array $lines, ?string $button = null, ?string $url = null): void
    {
        if (str_ends_with(strtolower((string) $user->email), '.invalid')) {
            return;      // test accounts: such an address can never get mail
        }
        try {
            Notification::route('mail', $user->email)->notifyNow(new OrionHostingMail(
                $subject, (string) ($user->name_first ?: $user->username), $lines, $button, $url,
            ));
        } catch (\Throwable $e) {
            Log::warning('orion-hosting: could not mail "'.$subject.'" to user '.$user->id.': '.$e->getMessage());
        }
    }

    /** A line to the owner in Discord. The address is in /srv/pterodactyl/var/orion-notify.json; no file, no message. */
    public static function tellOwner(string $text): void
    {
        try {
            $file = '/app/var/orion-notify.json';
            if (! is_file($file)) {
                return;
            }
            $hook = json_decode((string) file_get_contents($file), true)['discord_webhook'] ?? '';
            if (! is_string($hook) || ! str_starts_with($hook, 'https://')) {
                return;
            }
            Http::timeout(5)->post($hook, ['content' => mb_substr($text, 0, 1800), 'allowed_mentions' => ['parse' => []]]);
        } catch (\Throwable $e) {
            Log::warning('orion-hosting: could not send the Discord line: '.$e->getMessage());
        }
    }

    /** A server was deleted: it is no longer on a plan, and orders that waited for it are closed. */
    public static function forget(Server $server): void
    {
        self::ready();
        OrionHostingSleep::forget((int) $server->id);
        OrionHostingShare::forget((int) $server->id);
        OrionHostingCare::forget((int) $server->id);
        OrionHostingWatch::forget((int) $server->id);
        OrionHostingProxy::forget((int) $server->id);
        OrionHostingTickets::forget((int) $server->id);
        if (class_exists('OrionHostingStore')) {
            OrionHostingStore::forget((int) $server->id);
        }
        DB::table(self::SERVERS)->where('server_id', $server->id)->delete();
        DB::table(self::ORDERS)->where('target_server_id', $server->id)->where('status', 'pending')
            ->update(['status' => 'cancelled', 'admin_note' => 'The server was deleted.', 'handled_at' => now(), 'updated_at' => now()]);
    }
}

/** Every mail this add-on sends to a member: a greeting, a few lines, and one button. Sent at once. */
final class OrionHostingMail extends BaseNotification
{
    public function __construct(
        public string $subject,
        public string $name,
        public array $lines,
        public ?string $button = null,
        public ?string $url = null,
    ) {}

    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        $mail = (new MailMessage())->subject($this->subject.' - '.config('app.name'))->greeting('Hello '.$this->name.'!');
        foreach ($this->lines as $line) {
            $mail->line($line);
        }
        if ($this->button !== null && $this->url !== null) {
            $mail->action($this->button, $this->url);
        }

        return $mail->line('Questions? Ask in our Discord.');
    }
}
