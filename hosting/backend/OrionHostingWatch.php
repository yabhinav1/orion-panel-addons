<?php

// Orion Hosting version 2.5: news by Discord, the daily report, abuse, busy machines, owner logins.
//
//   1. DMs from Annie: the important member mails (a server that keeps crashing, renew reminders,
//      suspensions, deletions, ticket answers, VPS endings) are also queued here (alert()). Annie takes
//      what is waiting once a minute through her own door, /orion-hosting/bot/news (OrionHostingCare::bot),
//      and sends each as a DM. Only members who connected Discord. Setting "discord_dm".
//   2. The panel's numbers for the daily report, /orion-hosting/bot/report. The report itself is put
//      together by a job of the host's own (not in this repository), which posts it in Discord
//      every morning.
//   3. Mining and abuse: the CPU watch on each machine (a script of the host's own, not in this repository) reports through the
//      machine door, /orion-hosting/sleep/watch. A known mining program, or 60 minutes at full CPU,
//      suspends a FREE server and tells its member (setting "abuse_suspend"). A paid server, or one made
//      by hand, is only reported to the owner. A server stopped this way cannot be renewed back while it
//      is suspended; the owner brings it back by unsuspending it in the panel.
//   4. Busy machines: a new free server never goes to a machine whose memory is over "free_busy_memory"
//      percent (or whose disk is 85% full). When no machine has room, free plans say "Busy right now"
//      and come back by themselves. Setting "free_busy".
//   5. A Discord line when an owner account logs in from a browser or network not seen before.
//      Setting "login_alert".

use App\Models\Backup;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use App\Services\Servers\SuspensionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

final class OrionHostingWatch
{
    public const DMS = 'orion_hosting_dms';

    public const ABUSE = 'orion_hosting_abuse';

    public const LOGINS = 'orion_hosting_logins';

    public static function ready(): void
    {
        if (! Schema::hasTable(self::DMS)) {
            Schema::create(self::DMS, function (Blueprint $t): void {
                $t->increments('id');
                $t->unsignedInteger('user_id');
                $t->string('discord_id', 22);
                $t->string('subject', 200);
                $t->text('body');
                $t->string('button', 80)->nullable();
                $t->string('url', 300)->nullable();
                $t->timestamp('created_at')->nullable();
                $t->timestamp('sent_at')->nullable()->index();
            });
        }
        if (! Schema::hasTable(self::ABUSE)) {
            Schema::create(self::ABUSE, function (Blueprint $t): void {
                $t->unsignedInteger('server_id')->primary();
                $t->string('kind', 10);
                $t->string('detail', 200);
                $t->timestamp('at')->nullable();
            });
        }
        if (! Schema::hasTable(self::LOGINS)) {
            Schema::create(self::LOGINS, function (Blueprint $t): void {
                $t->increments('id');
                $t->unsignedInteger('user_id');
                $t->string('fingerprint', 64);
                $t->string('ip', 64);
                $t->timestamp('seen_at')->nullable();
                $t->unique(['user_id', 'fingerprint']);
            });
        }
    }

    // ------------------------------------------------------------------ 1. DMs from Annie

    /** A mail to a member that also goes out as a Discord DM from Annie. */
    public static function alert(User $user, string $subject, array $lines, ?string $button = null, ?string $url = null): void
    {
        OrionHosting::mail($user, $subject, $lines, $button, $url);
        self::dm($user, $subject, $lines, $button, $url);
    }

    /** Queues a DM for Annie. Nothing happens for members without Discord connected, or when "discord_dm" is off. */
    public static function dm(User $user, string $subject, array $lines, ?string $button = null, ?string $url = null): void
    {
        try {
            if (! OrionHosting::on('discord_dm')) {
                return;
            }
            $discord = (string) DB::table('social_logins')->where('user_id', $user->id)->where('provider', 'discord')->value('provider_user_id');
            if (! preg_match('/^\d{15,22}$/', $discord)) {
                return;
            }
            DB::table(self::DMS)->insert([
                'user_id' => $user->id, 'discord_id' => $discord, 'subject' => mb_substr($subject, 0, 200),
                'body' => mb_substr(implode("\n\n", array_map(fn ($l) => trim((string) $l), $lines)), 0, 3000),
                'button' => $button !== null ? mb_substr($button, 0, 80) : null,
                'url' => $url !== null && str_starts_with($url, 'https://') ? mb_substr($url, 0, 300) : null,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('orion-hosting: could not queue a DM for user '.$user->id.': '.$e->getMessage());
        }
    }

    /** For Annie: what is waiting (handed out once; news older than a day is dropped, not sent late). */
    public static function news(): array
    {
        Cache::put('orion-hosting:annie-news-seen', time(), 7 * 86400);
        DB::table(self::DMS)->where('created_at', '<', now()->subDays(3))->delete();
        $rows = DB::table(self::DMS)->whereNull('sent_at')->where('created_at', '>=', now()->subDay())->orderBy('id')->limit(20)->get();
        if ($rows->isEmpty()) {
            return [];
        }
        DB::table(self::DMS)->whereIn('id', $rows->pluck('id')->all())->whereNull('sent_at')->update(['sent_at' => now()]);

        return $rows->map(fn ($r) => ['discord' => $r->discord_id, 'subject' => $r->subject, 'text' => $r->body, 'button' => $r->button, 'url' => $r->url])->values()->all();
    }

    // ------------------------------------------------------------------ 2. the daily report

    /** The panel's part of the morning report: plain lines, and the ones that need a look. */
    public static function report(): array
    {
        $day = now()->subDay();
        $lines = [];
        $look = [];

        $users = User::query()->where('created_at', '>=', $day)->count();
        $made = DB::table(OrionHosting::SERVERS)->join('servers', 'servers.id', '=', OrionHosting::SERVERS.'.server_id')
            ->where('servers.created_at', '>=', $day)->pluck(OrionHosting::SERVERS.'.price');
        $paidMade = $made->filter(fn ($p) => (float) $p > 0)->count();
        $lines[] = '**New:** '.$users.' account'.($users === 1 ? '' : 's').', '.($made->count() - $paidMade).' free server'.($made->count() - $paidMade === 1 ? '' : 's').', '.$paidMade.' paid';

        $done = DB::table(OrionHosting::ORDERS)->where('status', 'done')->where('handled_at', '>=', $day)->where('price', '>', 0)->get(['price', 'currency']);
        $money = [];
        foreach ($done as $o) {
            $money[(string) ($o->currency ?: OrionHosting::setting('currency'))] = ($money[(string) ($o->currency ?: OrionHosting::setting('currency'))] ?? 0) + (float) $o->price;
        }
        $waiting = DB::table(OrionHosting::ORDERS)->where('status', 'pending')->count();
        $lines[] = '**Orders:** '.$done->count().' paid'.($money ? ' ('.implode(' + ', array_map(fn ($c, $v) => $c.rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.'), array_keys($money), $money)).')' : '').', '.$waiting.' waiting for you';
        if ($waiting > 0) {
            $look[] = $waiting.' order'.($waiting === 1 ? '' : 's').' waiting in Admin -> Hosting -> Orders';
        }
        $tickets = Schema::hasTable(OrionHostingTickets::TABLE) ? DB::table(OrionHostingTickets::TABLE)->where('status', 'open')->count() : 0;
        if ($tickets > 0) {
            $lines[] = '**Tickets open:** '.$tickets;
            $look[] = $tickets.' open ticket'.($tickets === 1 ? '' : 's');
        }

        $crashed = DB::table(OrionHostingCare::WATCH)->where('crash_at', '>=', $day)->count();
        $gaveUp = DB::table(OrionHostingCare::WATCH)->where('gave_up_at', '>=', $day)->count();
        $suspended = DB::table(OrionHosting::SERVERS)->where('suspended_at', '>=', $day)->count();
        $abuse = DB::table(self::ABUSE)->where('at', '>=', $day)->count();
        $lines[] = '**Servers:** '.$crashed.' crashed'.($gaveUp ? ' ('.$gaveUp.' left off after too many)' : '').', '.$suspended.' suspended (not renewed)'.($abuse ? ', '.$abuse.' stopped for mining or full CPU' : '');

        foreach (Node::query()->orderBy('id')->get() as $node) {
            $live = OrionHosting::live($node);
            if (! $live['ok']) {
                $lines[] = '**Machine '.$node->name.':** not answering';
                $look[] = 'machine '.$node->name.' is not answering';
                continue;
            }
            $lines[] = '**Machine '.$node->name.':** memory '.$live['memory'].'%, disk '.$live['disk'].'%, CPU '.$live['cpu'].'%, '.$live['running'].' of '.$live['servers'].' servers running'.(self::busy((int) $node->id, true) ? ' (busy: no new free servers here)' : '');
            if ($live['disk'] >= 85) {
                $look[] = 'disk on '.$node->name.' is '.$live['disk'].'% full';
            }
        }

        // withTrashed: a backup that was copied away and then removed from the machine still counts
        $good = Backup::withTrashed()->where('created_at', '>=', $day)->where('is_successful', true)->whereNotNull('completed_at')->count();
        $bad = Backup::withTrashed()->where('created_at', '>=', $day)->where('is_successful', false)->whereNotNull('completed_at')->count();
        $last = max((string) Backup::withTrashed()->where('is_successful', true)->whereNotNull('completed_at')->max('completed_at'), (string) DB::table(OrionHostingCare::WATCH)->max('backup_at'));
        $lines[] = '**Backups:** '.$good.' made'.($bad ? ', '.$bad.' failed' : '').($last !== '' ? ', newest '.Carbon::parse($last)->diffForHumans(null, true).' old' : '');
        if ($bad > 0) {
            $look[] = $bad.' backup'.($bad === 1 ? '' : 's').' failed';
        }

        $vps = DB::table(OrionHostingVps::TABLE)->where('stage', '<', 2)->count();
        if ($vps > 0) {
            $lines[] = '**VPS running:** '.$vps;
        }
        $seen = (int) Cache::get('orion-hosting:annie-news-seen', 0);
        if ($seen > 0 && time() - $seen > 600) {
            $look[] = 'Annie has not picked up Orion DMs for '.Carbon::createFromTimestamp($seen)->diffForHumans(null, true);
        }

        return ['lines' => $lines, 'look' => $look];
    }

    // ------------------------------------------------------------------ 3. mining and abuse

    /** From the CPU watch on a machine: ?uuid=&kind=miner|cpu&minutes=&pct=&limit=&found= */
    public static function machineEvent(Request $request): JsonResponse
    {
        $uuid = (string) $request->query('uuid');
        $kind = $request->query('kind') === 'miner' ? 'miner' : 'cpu';
        $minutes = max(0, (int) $request->query('minutes'));
        $pct = max(0, (int) $request->query('pct'));
        $limit = max(0, (int) $request->query('limit'));
        $found = mb_substr((string) preg_replace('/[^a-z0-9 ,._-]/i', '', (string) $request->query('found')), 0, 100);
        $what = $kind === 'miner'
            ? 'a mining program ('.$found.') is running in it'
            : 'it used its full CPU ('.$pct.'% of the '.$limit.'% it may use) for '.$minutes.' minutes without a break';

        $server = preg_match('/^[0-9a-f-]{36}$/', $uuid) ? Server::query()->where('uuid', $uuid)->first() : null;
        if ($server === null) {
            if (Cache::add('orion-hosting:abuse-told:'.$uuid.':'.$kind, 1, 6 * 3600)) {
                OrionHosting::tellOwner('**Orion:** a server the panel does not list ('.mb_substr($uuid, 0, 8).'): '.$what.'.');
            }

            return new JsonResponse(['ok' => true, 'did' => 'told']);
        }
        $owner = User::query()->find($server->owner_id);
        $row = DB::table(OrionHosting::SERVERS)->where('server_id', $server->id)->first();
        $free = $row !== null && (float) $row->price <= 0;
        $who = '**"'.$server->name.'"** of **'.($owner->username ?? '?').'**'.($row !== null ? ' ('.$row->plan_name.($free ? ', free' : ', paid').')' : ' (made by hand)');
        $link = url('/server/'.$server->uuidShort);

        if ($free && OrionHosting::on('abuse_suspend') && ! $server->isSuspended() && ($kind === 'miner' || $minutes >= 60)) {
            app(SuspensionService::class)->toggle($server, 'suspend');
            DB::table(self::ABUSE)->updateOrInsert(['server_id' => $server->id], ['kind' => $kind, 'detail' => mb_substr($what, 0, 200), 'at' => now()]);
            Log::warning('orion-hosting: suspended "'.$server->name.'" ('.$server->uuid.'): '.$what);
            if ($owner !== null) {
                self::alert($owner, '"'.$server->name.'" was stopped', [
                    'Your free server **'.$server->name.'** was suspended because '.$what.'.',
                    $kind === 'miner'
                        ? 'Mining is not allowed on Orion (see the rules).'
                        : 'A free server may not run at full CPU for an hour: it looks like mining and slows everyone else down.',
                    'If you think this is a mistake, open a ticket on My servers and tell us what was running.',
                ], 'Open My servers', url('/my-servers'));
            }
            OrionHosting::tellOwner('**Orion: suspended** the server '.$who.': '.$what.'. It stays suspended and cannot be renewed back. To bring it back, unsuspend it in the panel (Admin -> Servers). '.$link);

            return new JsonResponse(['ok' => true, 'did' => 'suspended']);
        }
        if (Cache::add('orion-hosting:abuse-told:'.$server->id.':'.$kind, 1, 6 * 3600)) {
            OrionHosting::tellOwner(($kind === 'miner' ? '**Orion ALARM:** ' : '**Orion:** ').'the server '.$who.': '.$what.'. '
                .($kind === 'cpu' ? 'Crypto mining looks like this; a busy Minecraft server can too. ' : '')
                .($row === null || ! $free ? 'Not stopped: only free servers are stopped by themselves. ' : ($kind === 'cpu' ? 'A free server is stopped after 60 minutes of this. ' : ''))
                .'Have a look: '.$link);
        }

        return new JsonResponse(['ok' => true, 'did' => 'told']);
    }

    /** Was this server stopped for abuse (and is it still suspended)? Then renewing does not bring it back. */
    public static function stopped(Server $server): bool
    {
        return $server->isSuspended() && DB::table(self::ABUSE)->where('server_id', $server->id)->exists();
    }

    public static function forget(int $serverId): void
    {
        DB::table(self::ABUSE)->where('server_id', $serverId)->delete();
    }

    // ------------------------------------------------------------------ 4. busy machines

    /** Too busy for one more free server? Read from the last check (every five minutes). Unknown = not busy. */
    public static function busy(int $nodeId, bool $evenIfOff = false): bool
    {
        if (! $evenIfOff && ! OrionHosting::on('free_busy')) {
            return false;
        }
        static $last = [];
        if (! array_key_exists($nodeId, $last)) {
            $last[$nodeId] = DB::table(OrionHosting::SAMPLES)->where('node_id', $nodeId)->orderByDesc('id')->first(['ok', 'memory', 'disk', 'at']);
        }
        $s = $last[$nodeId];
        if ($s === null || ! $s->ok || Carbon::parse($s->at)->lt(now()->subMinutes(20))) {
            return false;
        }

        return (int) $s->memory >= max(50, min(95, (int) OrionHosting::setting('free_busy_memory'))) || (int) $s->disk >= 85;
    }

    // ------------------------------------------------------------------ 6. if annie.monster is lost (version 2.6)

    /** Is the annie.monster fallback on? Set from outside through /orion-hosting/bot/fallback. */
    public static function fallback(): bool
    {
        return OrionHosting::setting('site_fallback') === '1';
    }

    /** The quick flag the panel reads on every request (hooks/boot.php); also refreshed every five minutes. */
    public static function syncFallback(): void
    {
        Cache::forever('orion-hosting:site-fallback', OrionHosting::setting('site_fallback') === '1' ? 1 : 0);
    }

    /** An address on annie.monster, moved to annie.dpdns.org while the fallback is on. */
    public static function swap(string $url): string
    {
        if (! self::fallback()) {
            return $url;
        }

        // panel. and status. keep their name; the website (www. or none) is annie.dpdns.org
        $url = (string) preg_replace('~://(panel|status)\.annie\.monster(?=[/:?#]|$)~i', '://$1.annie.dpdns.org', $url);

        return (string) preg_replace('~://(www\.)?annie\.monster(?=[/:?#]|$)~i', '://annie.dpdns.org', $url);
    }

    // ------------------------------------------------------------------ 5. owner logins

    /** After any login: an owner account from a browser or network not seen before gets a Discord line. */
    public static function login(User $user): void
    {
        try {
            if (! $user->root_admin || ! OrionHosting::on('login_alert')) {
                return;
            }
            OrionHosting::ready();
            $request = request();
            // version 2.14.2: nothing here is taken from a header the visitor can write. The address is the one
            // the web server in front hands on (it must remove a forged CF-Connecting-IP and write X-Forwarded-For
            // itself), and the country is looked up in our own list instead of read from CF-IPCountry.
            $ip = OrionHosting::visitorIp($request);
            $country = OrionHosting::countryOf($ip);
            $browser = self::browser((string) $request->userAgent());
            // the network, not the exact address: phones change their address all the time
            $net = str_contains($ip, ':') ? implode(':', array_slice(explode(':', $ip), 0, 3)) : implode('.', array_slice(explode('.', $ip), 0, 2));
            $print = hash('sha256', $browser.'|'.$country.'|'.$net);
            // before 2.14.2 the country was empty whenever the panel was not behind Cloudflare: those are still known
            $before = hash('sha256', $browser.'||'.$net);
            $known = DB::table(self::LOGINS)->where('user_id', $user->id)->whereIn('fingerprint', [$print, $before])->exists();
            DB::table(self::LOGINS)->updateOrInsert(['user_id' => $user->id, 'fingerprint' => $print], ['ip' => mb_substr($ip, 0, 64), 'seen_at' => now()]);
            if ($known) {
                return;
            }
            OrionHosting::tellOwner('**Owner login from somewhere new:** **'.$user->username.'** logged in with '.$browser.' from '.$ip.($country !== '' ? ' ('.$country.')' : '')
                .' at '.now()->format('j M, H:i').' UTC. If this was not you: change the password now and turn on 2-step login.');
        } catch (\Throwable $e) {
            Log::warning('orion-hosting: the login check failed: '.$e->getMessage());
        }
    }

    /** "Chrome on Windows", from the browser's own description. */
    public static function browser(string $agent): string
    {
        $name = 'a browser';
        foreach (['Edg/' => 'Edge', 'OPR/' => 'Opera', 'SamsungBrowser' => 'Samsung Internet', 'Firefox/' => 'Firefox', 'Chrome/' => 'Chrome', 'Safari/' => 'Safari'] as $needle => $label) {
            if (str_contains($agent, $needle)) {
                $name = $label;
                break;
            }
        }
        $os = 'an unknown system';
        foreach (['Android' => 'Android', 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Windows' => 'Windows', 'Mac OS X' => 'Mac', 'CrOS' => 'ChromeOS', 'Linux' => 'Linux'] as $needle => $label) {
            if (str_contains($agent, $needle)) {
                $os = $label;
                break;
            }
        }

        return $name.' on '.$os;
    }

    // ------------------------------------------------------------------ the owner's settings

    public static function settingsPart(): string
    {
        $field = [OrionHostingAdmin::class, 'field'];
        $seen = (int) Cache::get('orion-hosting:annie-news-seen', 0);
        $pill = '<span class="pill '.($seen > 0 && time() - $seen < 300 ? 'ok' : 'bad').'">Annie: '.($seen === 0 ? 'has not picked up DMs yet (needs her restart once)' : (time() - $seen < 300 ? 'picking up DMs' : 'last picked up '.(int) round((time() - $seen) / 60).' min ago')).'</span>';

        return OrionHostingAdminMore::group('set-watch', 'Alerts and safety', 'DMs to members, stopping miners, pausing free servers on a busy machine, and a line in Discord for owner logins.',
            '<p>'.$pill.'</p>'
            .OrionHostingAdminMore::sw('Annie DMs members', 'Crashes, renew reminders, suspensions, deletions and ticket answers also go to the member as a Discord DM from Annie (members with Discord connected). The mail still goes out.', 'discord_dm', OrionHosting::on('discord_dm'))
            .OrionHostingAdminMore::sw('Stop free servers that mine', 'A mining program, or 60 minutes at full CPU, suspends a free server and tells its member. Paid servers are only reported to you.', 'abuse_suspend', OrionHosting::on('abuse_suspend'))
            .OrionHostingAdminMore::sw('Pause free servers on a busy machine', 'No new free server goes to a machine whose memory is over the number below (or disk 85% full). Free plans say "Busy right now" and come back by themselves.', 'free_busy', OrionHosting::on('free_busy'))
            .'<div class="fields" style="margin-top:18px">'.$field('Busy above this much memory used (%)', 'free_busy_memory', OrionHosting::setting('free_busy_memory'), 'number', 'min="50" max="95"').'</div>'
            .OrionHostingAdminMore::sw('Tell me about owner logins', 'A Discord line when an owner account logs in from a browser or network not seen before.', 'login_alert', OrionHosting::on('login_alert'))
            .OrionHostingAdminMore::sw('Hide what admins do on members\' servers', 'Opening a member\'s files, editing, starting or stopping their server as an admin does not show in that server\'s Activity log. Your own servers still show everything.', 'hide_admin', OrionHosting::on('hide_admin')));
    }
}
