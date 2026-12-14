<?php

// Orion Subdomains for the Reviactyl panel.
//
// A Minecraft server's owner picks a name (and, when there is more than one, a domain) on the
// server's "Subdomain" page. The add-on then makes two entries in that domain (through Cloudflare):
//   NAME.domain                    -> orion's address
//   _minecraft._tcp.NAME.domain    -> the server's port (so players need not type the port)
// Every name points at the machine the server is on and nowhere else: a member cannot send a
// name to another machine.
// One name per server. Changing it or deleting the server takes the old entries out again.
// A name can be used once only, whichever domain: nobody can copy another server's name on
// the other domain.
//
// The domains, orion's address and the Cloudflare keys are in /app/var/orion-subdomains.json
// (on orion: /srv/pterodactyl/var/orion-subdomains.json):
//   {"target_ip": "1.2.3.4", "domains": [
//      {"base_domain": "one.example.org", "zone_id": "...", "cloudflare_token": "..."},
//      {"base_domain": "two.example.org", "zone_id": "...", "cloudflare_token": "..."}]}
// The first domain in the list is the one offered first. The older form with a single
// "base_domain" / "zone_id" / "cloudflare_token" at the top still works.
// More than one machine: add  "machines": {"2": "5.6.7.8"}  (the machine's number in
// Admin -> Nodes, and its public address). Servers on a machine that is not listed use target_ip.
//
// TCPShield (since 2026-12-08): a domain entry with  "tcpshield_target": "xxxx.tcpshield.com"  is
// protected. A name there is ONE entry  NAME.domain -> CNAME to TCPShield (players type no port);
// TCPShield sends everyone to mc-router on orion (port 25599, container orion-router), which reads
// the name the player typed and passes them to the server. Its list is /app/var/router/routes.json,
// written here. Every 5 minutes check() pings a protected server through TCPShield and directly:
// when TCPShield fails 3 times in a row while the server answers directly (TCPShield down, or the
// free 1 TB a month used up), every name of that domain is switched to the direct entries (A + SRV)
// and the owner's Discord channel gets a line; when TCPShield works again 3 times in a row, back.
// The state is in /app/var/router/mode.json. Bedrock players always use the direct address.

use App\Exceptions\DisplayException;
use App\Facades\Activity;
use App\Models\Allocation;
use App\Models\Server;
use App\Repositories\Agent\DaemonFileRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;

if (! class_exists('OrionSubdomains')) {
    final class OrionSubdomains
    {
        private const TABLE = 'orion_subdomains';

        private const CONFIG = '/app/var/orion-subdomains.json';

        private const ROUTES = '/app/var/router/routes.json';

        private const MODE = '/app/var/router/mode.json';

        /** mc-router's port on orion: never given to a server */
        public const ROUTER_PORT = 25599;

        /** @return array<string, mixed> */
        private static function settings(): array
        {
            static $settings = null;

            return $settings ??= (array) require __DIR__.'/settings.php';
        }

        /**
         * The domains with their Cloudflare keys, keyed by domain, in the order of the settings
         * file. Empty when the add-on is not switched on yet.
         *
         * @return array<string, array{token: string, zone: string, domain: string, ip: string}>
         */
        private static function domains(): array
        {
            if (! is_readable(self::CONFIG)) {
                return [];
            }
            $c = json_decode((string) file_get_contents(self::CONFIG), true);
            if (! is_array($c)) {
                return [];
            }
            $ip = trim((string) ($c['target_ip'] ?? ''));
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return [];
            }
            $list = isset($c['domains']) && is_array($c['domains']) ? $c['domains'] : [$c];
            $out = [];
            foreach ($list as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $domain = strtolower(trim((string) ($entry['base_domain'] ?? ''), ' .'));
                if (empty($entry['cloudflare_token']) || empty($entry['zone_id']) || ! preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $domain)) {
                    continue;
                }
                $shield = strtolower(trim((string) ($entry['tcpshield_target'] ?? ''), ' .'));
                $out[$domain] = ['token' => (string) $entry['cloudflare_token'], 'zone' => (string) $entry['zone_id'], 'domain' => $domain, 'ip' => $ip,
                    'shield' => preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $shield) ? $shield : ''];
            }

            return $out;
        }

        /** The address a server's name points at: its own machine's if listed under "machines", else orion's. */
        private static function ipFor(Server $server, string $default): string
        {
            $c = is_readable(self::CONFIG) ? json_decode((string) file_get_contents(self::CONFIG), true) : null;
            $machines = is_array($c) && isset($c['machines']) && is_array($c['machines']) ? $c['machines'] : [];
            $ip = trim((string) ($machines[(string) $server->node_id] ?? ''));

            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $ip : $default;
        }

        private static function table(): void
        {
            static $checked = false;
            if ($checked) {
                return;
            }
            $checked = true;
            if (! Schema::hasTable(self::TABLE)) {
                Schema::create(self::TABLE, function (Blueprint $t) {
                    $t->id();
                    $t->unsignedInteger('server_id')->unique();
                    $t->string('name', 63)->unique();
                    $t->string('domain', 191);
                    $t->unsignedInteger('port');
                    $t->string('a_record', 64)->nullable();
                    $t->string('srv_record', 64)->nullable();
                    $t->timestamps();
                });
            }
            if (! Schema::hasColumn(self::TABLE, 'custom_host')) {
                // a member's own domain (the whole address); such a row has domain "custom"
                Schema::table(self::TABLE, function (Blueprint $t) {
                    $t->string('custom_host', 253)->nullable();
                });
            }
        }

        private static function mayEdit(Request $request, Server $server): bool
        {
            $user = $request->user();

            return $user !== null && ($user->root_admin || (int) $server->owner_id === (int) $user->id);
        }

        private static function port(Server $server): int
        {
            $server->loadMissing('allocation');

            return (int) ($server->allocation->port ?? 0);
        }

        private static function cloudflare(array $config): PendingRequest
        {
            return Http::withToken($config['token'])
                ->baseUrl('https://api.cloudflare.com/client/v4/zones/'.$config['zone'].'/')
                ->acceptJson()->asJson()->timeout(12);
        }

        /** The first error text of a Cloudflare answer, for the log only. */
        private static function why($response): string
        {
            return (string) ($response->json('errors.0.message') ?? ('HTTP '.$response->status()));
        }

        /** @return array<string, mixed> */
        private static function srvBody(string $host, int $port): array
        {
            return [
                'type' => 'SRV',
                'name' => '_minecraft._tcp.'.$host,
                'ttl' => 300,
                'data' => ['priority' => 0, 'weight' => 5, 'port' => $port, 'target' => $host],
                'comment' => 'orion panel: a member server',
            ];
        }

        /** Takes entries out of a domain. Missing ones are fine. Without the domain's key nothing can be done. */
        private static function drop(?array $config, ?string ...$ids): void
        {
            if ($config === null) {
                return;
            }
            foreach (array_filter($ids) as $id) {
                try {
                    $r = self::cloudflare($config)->delete('dns_records/'.$id);
                    if (! $r->successful() && $r->status() !== 404) {
                        Log::warning('orion-subdomains: could not delete DNS entry '.$id.': '.self::why($r));
                    }
                } catch (\Throwable $e) {
                    Log::warning('orion-subdomains: could not delete DNS entry '.$id.': '.$e->getMessage());
                }
            }
        }

        /** @return array<string, mixed> */
        private static function describe(?object $row, bool $shielded = false): ?array
        {
            if ($row === null) {
                return null;
            }
            if (! empty($row->custom_host)) {
                return [
                    'name' => $row->custom_host, 'domain' => 'custom', 'address' => $row->custom_host, 'custom' => true,
                    'with_port' => $row->custom_host.':'.$row->port, 'port' => (int) $row->port, 'since' => (string) $row->created_at,
                ];
            }
            $host = $row->name.'.'.$row->domain;

            return [
                'name' => $row->name,
                'domain' => $row->domain,
                'address' => $host,
                'with_port' => $shielded ? $host.':25565' : $host.':'.$row->port,
                'port' => (int) $row->port,
                'since' => (string) $row->created_at,
                'protected' => $shielded,
            ];
        }

        /** @return array<string, mixed> */
        public static function show(Request $request, Server $server): array
        {
            $domains = self::domains();
            $settings = self::settings();
            $row = null;
            if ($domains !== []) {
                self::table();
                $row = DB::table(self::TABLE)->where('server_id', $server->id)->first();
                // The server's port was changed on the Network page: move the name along.
                $port = self::port($server);
                if ($row !== null && ! empty($row->custom_host) && $port > 0 && (int) $row->port !== $port) {
                    DB::table(self::TABLE)->where('id', $row->id)->update(['port' => $port, 'updated_at' => now()]);
                    $row->port = $port;
                }
                $config = $row !== null ? ($domains[$row->domain] ?? null) : null;
                if ($row !== null && $config !== null && $port > 0 && (int) $row->port !== $port && self::shielded($config)) {
                    // protected: only the router's list knows the port
                    DB::table(self::TABLE)->where('id', $row->id)->update(['port' => $port, 'updated_at' => now()]);
                    $row->port = $port;
                    self::writeRoutes();
                } elseif ($row !== null && $config !== null && $port > 0 && (int) $row->port !== $port) {
                    try {
                        $host = $row->name.'.'.$row->domain;
                        $r = $row->srv_record
                            ? self::cloudflare($config)->put('dns_records/'.$row->srv_record, self::srvBody($host, $port))
                            : self::cloudflare($config)->post('dns_records', self::srvBody($host, $port));
                        if ($r->successful()) {
                            DB::table(self::TABLE)->where('id', $row->id)->update(['port' => $port, 'srv_record' => (string) $r->json('result.id'), 'updated_at' => now()]);
                            $row = DB::table(self::TABLE)->where('id', $row->id)->first();
                        }
                    } catch (\Throwable $e) {
                        Log::warning('orion-subdomains: could not move a name to the new port: '.$e->getMessage());
                    }
                }
            }

            return [
                'enabled' => $domains !== [],
                'domains' => array_keys($domains),
                'domain' => array_key_first($domains),
                'may_edit' => self::mayEdit($request, $server),
                'current' => self::describe($row, $row !== null && isset($domains[$row->domain]) && self::shielded($domains[$row->domain])),
                'direct_address' => self::directAddress($server),
                'port' => self::port($server),
                'own' => $row !== null && ! empty($row->custom_host)
                    ? self::ownEntries((string) $row->custom_host, (int) $row->port, self::ipFor($server, (string) array_values($domains)[0]['ip']), $request->boolean('fresh'), (int) $server->id)
                    : null,
                'target_ip' => $domains !== [] ? self::ipFor($server, (string) array_values($domains)[0]['ip']) : '',
                'bedrock' => $domains !== [] ? array_diff_key(self::bedrock($server), ['config' => 1]) : null,
                'rules' => ['min' => (int) $settings['min_length'], 'max' => (int) $settings['max_length'], 'per_day' => (int) $settings['changes_per_day']],
            ];
        }

        /** Why a name is not allowed, or null when it is fine. */
        public static function objection(string $name): ?string
        {
            $settings = self::settings();
            $min = (int) $settings['min_length'];
            $max = (int) $settings['max_length'];
            if (strlen($name) < $min || strlen($name) > $max) {
                return "The name must be $min to $max characters long.";
            }
            if (! preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $name)) {
                return 'Use only small letters, digits and single dashes, and do not start or end with a dash.';
            }
            if (in_array($name, (array) $settings['blocked_names'], true)) {
                return 'That name is not available.';
            }
            $plain = str_replace('-', '', $name);
            foreach ((array) $settings['blocked_words'] as $word) {
                if (str_contains($plain, (string) $word)) {
                    return 'That name is not available: it contains a word that is not allowed here.';
                }
            }

            return null;
        }

        /** @return array<string, mixed> */
        public static function save(Request $request, Server $server): array
        {
            if (! self::mayEdit($request, $server)) {
                throw new DisplayException('Only the owner of this server can set its name.');
            }
            $domains = self::domains();
            if ($domains === []) {
                throw new DisplayException('Subdomains are not switched on yet.');
            }
            self::table();

            $wanted = strtolower(trim((string) $request->input('domain', '')));
            if ($wanted === 'custom') {
                return self::saveOwn($request, $server, $domains);
            }
            $config = $wanted === '' ? reset($domains) : ($domains[$wanted] ?? null);
            if ($config === null || $config === false) {
                throw new DisplayException('That domain is not offered here.');
            }

            $name = strtolower(trim((string) $request->input('name')));
            if (($objection = self::objection($name)) !== null) {
                throw new DisplayException($objection);
            }
            $port = self::port($server);
            if ($port < 1) {
                throw new DisplayException('This server has no port yet.');
            }

            $old = DB::table(self::TABLE)->where('server_id', $server->id)->first();
            if ($old !== null && $old->name === $name && $old->domain === $config['domain'] && (int) $old->port === $port) {
                return self::show($request, $server);
            }
            if (DB::table(self::TABLE)->where('name', $name)->where('server_id', '!=', $server->id)->exists()) {
                throw new DisplayException('That name is already taken by another server.');
            }

            $limit = 'orion-subdomains:server:'.$server->id;
            if (RateLimiter::tooManyAttempts($limit, (int) self::settings()['changes_per_day'])) {
                throw new DisplayException('This server changed its name too often today. Try again tomorrow.');
            }

            $host = $name.'.'.$config['domain'];
            $oldConfig = $old !== null ? ($domains[$old->domain] ?? null) : null;
            $sameHost = $old !== null && $old->name === $name && $old->domain === $config['domain'];
            $made = [];
            try {
                // Never touch an entry that is already in the domain and is not ours.
                $ours = $sameHost ? array_filter([$old->a_record, $old->srv_record]) : [];
                foreach ([$host, '_minecraft._tcp.'.$host] as $existing) {
                    $found = self::cloudflare($config)->get('dns_records', ['name' => $existing, 'per_page' => 5]);
                    if (! $found->successful()) {
                        throw new \RuntimeException('lookup failed: '.self::why($found));
                    }
                    foreach ((array) $found->json('result') as $record) {
                        if (! in_array((string) ($record['id'] ?? ''), $ours, true)) {
                            throw new DisplayException('That name is already taken.');
                        }
                    }
                }
                // The same address again (only the port changed): the old entries must go first.
                // Another name or domain: the new one is made first, so a failure leaves the old one working.
                if ($sameHost) {
                    self::drop($oldConfig, $old->a_record, $old->srv_record);
                    DB::table(self::TABLE)->where('id', $old->id)->delete();
                    $old = null;
                }

                foreach (self::entries($config, $host, self::ipFor($server, $config['ip']), $port) as $body) {
                    $r = self::cloudflare($config)->post('dns_records', $body);
                    if (! $r->successful()) {
                        throw new \RuntimeException($body['type'].' entry refused: '.self::why($r));
                    }
                    $made[] = (string) $r->json('result.id');
                }

                if ($old !== null) {
                    DB::table(self::TABLE)->where('id', $old->id)->delete();
                }
                DB::table(self::TABLE)->insert([
                    'server_id' => $server->id, 'name' => $name, 'domain' => $config['domain'], 'port' => $port,
                    'a_record' => $made[0], 'srv_record' => $made[1] ?? null, 'created_at' => now(), 'updated_at' => now(),
                ]);
                if (self::shielded($config)) {
                    self::writeRoutes();
                    self::noThrottle($server);
                }
            } catch (DisplayException $e) {
                throw $e;
            } catch (\Throwable $e) {
                self::drop($config, ...$made);
                Log::warning('orion-subdomains: could not set the name '.$host.': '.$e->getMessage());
                throw new DisplayException('The name could not be set right now. Please try again in a few minutes.');
            }

            if ($old !== null) {
                // the old address's entries, in the domain they were made in
                self::drop($oldConfig, $old->a_record, $old->srv_record);
            }
            RateLimiter::hit($limit, 86400);
            self::sweep($domains);
            try {
                Activity::event('server:subdomain.set')->property(['address' => $host, 'port' => $port])->log();
            } catch (\Throwable) {
                // the activity log must never break the request
            }

            return self::show($request, $server);
        }

        /** @return array<string, mixed> */
        public static function remove(Request $request, Server $server): array
        {
            if (! self::mayEdit($request, $server)) {
                throw new DisplayException('Only the owner of this server can remove its name.');
            }
            self::forget($server);
            try {
                Activity::event('server:subdomain.remove')->log();
            } catch (\Throwable) {
                // the activity log must never break the request
            }

            return self::show($request, $server);
        }

        /** Takes a server's name out of its domain and out of our list. Also used when a server is deleted. */
        public static function forget(Server $server): void
        {
            if (! Schema::hasTable(self::TABLE)) {
                return;
            }
            $row = DB::table(self::TABLE)->where('server_id', $server->id)->first();
            if ($row === null) {
                return;
            }
            self::drop(self::domains()[$row->domain] ?? null, $row->a_record, $row->srv_record);
            DB::table(self::TABLE)->where('id', $row->id)->delete();
            self::writeRoutes();
        }

        // ---- A member's own domain -----------------------------------------------------------
        //
        // A member who has a domain of their own picks "My own domain" and types the address
        // (play.theirdomain.com). Nothing is created anywhere by us: the page shows the two
        // entries they must add where they manage that domain, and looks up whether they are
        // there yet. Annie's domains and the domains offered in the list are refused here.

        /** @return array<string, mixed> */
        private static function saveOwn(Request $request, Server $server, array $domains): array
        {
            $host = strtolower(trim((string) $request->input('name')));
            $host = rtrim((string) preg_replace('#^[a-z]+://#', '', $host), './');
            if (! preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/', $host)) {
                throw new DisplayException('Type the full address players should use, for example play.yourdomain.com.');
            }
            foreach (array_keys($domains) as $offered) {
                if ($host === $offered || str_ends_with($host, '.'.$offered)) {
                    throw new DisplayException('For a name on '.$offered.' pick that domain in the list instead.');
                }
            }
            foreach ((array) (self::settings()['reserved_domains'] ?? ['annie.monster', 'annie.dpdns.org']) as $reserved) {
                if ($host === $reserved || str_ends_with($host, '.'.$reserved)) {
                    throw new DisplayException('That domain cannot be used here.');
                }
            }
            $port = self::port($server);
            if ($port < 1) {
                throw new DisplayException('This server has no port yet.');
            }
            $old = DB::table(self::TABLE)->where('server_id', $server->id)->first();
            if ($old !== null && ($old->custom_host ?? null) === $host) {
                return self::show($request, $server);
            }
            $limit = 'orion-subdomains:server:'.$server->id;
            if (RateLimiter::tooManyAttempts($limit, (int) self::settings()['changes_per_day'])) {
                throw new DisplayException('This server changed its name too often today. Try again tomorrow.');
            }
            if ($old !== null) {
                // a name from the list that this server had: its entries go
                self::drop($domains[$old->domain] ?? null, $old->a_record, $old->srv_record);
                DB::table(self::TABLE)->where('id', $old->id)->delete();
            }
            DB::table(self::TABLE)->insert([
                'server_id' => $server->id, 'name' => '~own~'.$server->id, 'domain' => 'custom', 'port' => $port,
                'a_record' => null, 'srv_record' => null, 'custom_host' => $host, 'created_at' => now(), 'updated_at' => now(),
            ]);
            RateLimiter::hit($limit, 86400);
            try {
                Activity::event('server:subdomain.set')->property(['address' => $host, 'port' => $port, 'own_domain' => true])->log();
            } catch (\Throwable) {
                // the activity log must never break the request
            }

            return self::show($request, $server);
        }

        /**
         * The two entries for a member's own domain, each with "found" = true, false, or null when
         * the lookup itself did not work.
         *
         * @return array<int, array<string, mixed>>
         */
        private static function ownEntries(string $host, int $port, string $ip, bool $fresh, int $serverId): array
        {
            $key = 'orion-subdomains:own:'.md5($host.'|'.$port.'|'.$ip);
            if ($fresh && ! RateLimiter::tooManyAttempts('orion-subdomains:check:'.$serverId, 12)) {
                RateLimiter::hit('orion-subdomains:check:'.$serverId, 60);
                Cache::forget($key);
            }
            $found = Cache::remember($key, 120, function () use ($host, $port, $ip): array {
                $a = self::lookup($host, 1);
                $srv = self::lookup('_minecraft._tcp.'.$host, 33);
                $srvOk = null;
                if ($srv !== null) {
                    $srvOk = false;
                    foreach ($srv as $data) {
                        $parts = preg_split('/\s+/', trim($data)) ?: [];
                        if (count($parts) === 4 && (int) $parts[2] === $port && $parts[3] === $host) {
                            $srvOk = true;
                        }
                    }
                }

                return ['a' => $a === null ? null : in_array($ip, $a, true), 'srv' => $srvOk];
            });

            return [
                ['type' => 'A', 'name' => $host, 'value' => $ip, 'found' => $found['a']],
                ['type' => 'SRV', 'name' => '_minecraft._tcp.'.$host, 'value' => '0 5 '.$port.' '.$host, 'priority' => 0, 'weight' => 5, 'port' => $port, 'target' => $host, 'found' => $found['srv']],
            ];
        }

        /** @return array<int, string>|null what the internet answers for that name, null when asking failed */
        private static function lookup(string $name, int $type): ?array
        {
            try {
                $r = Http::withHeaders(['accept' => 'application/dns-json'])->timeout(6)->get('https://cloudflare-dns.com/dns-query', ['name' => $name, 'type' => $type]);
                if (! $r->successful() || ! is_array($r->json())) {
                    return null;
                }
                $out = [];
                foreach ((array) $r->json('Answer') as $answer) {
                    if ((int) ($answer['type'] ?? 0) === $type) {
                        $out[] = strtolower(rtrim((string) ($answer['data'] ?? ''), '.'));
                    }
                }

                return $out;
            } catch (\Throwable) {
                return null;
            }
        }

        /** The server engine's downloader does not follow redirects, and Geyser's "latest" links are redirects. */
        private static function finalUrl(string $url): string
        {
            for ($i = 0; $i < 5; $i++) {
                $r = Http::withoutRedirecting()->timeout(10)->head($url);
                $next = (string) $r->header('Location');
                if ($r->status() < 300 || $r->status() >= 400 || $next === '') {
                    break;
                }
                if (str_starts_with($next, '/')) {
                    $next = 'https://download.geysermc.org'.$next;
                }
                if (! str_starts_with($next, 'https://download.geysermc.org/')) {
                    throw new \RuntimeException('unexpected download address');
                }
                $url = $next;
            }

            return $url;
        }

        // ---- Bedrock (phones, consoles, Windows edition) ------------------------------------
        //
        // Bedrock players reach a Java server through the free plugin Geyser (with Floodgate they
        // need no Java account). Two things are different from Java:
        //   - Bedrock cannot look up a port from a name, so its players type address AND port.
        //   - Geyser cannot share the Java port for this: Bedrock players first talk to Geyser
        //     over TCP on the Bedrock port, and the Java server already uses its own port for
        //     TCP. (Sharing still starts, but then players can only join through Geyser's outside
        //     link service, not with address and port.)
        // So "Add Bedrock support" gives the server one more port of this machine, only for
        // Bedrock, and writes that port into Geyser's settings.

        private const GEYSER = 'https://download.geysermc.org/v2/projects/geyser/versions/latest/builds/latest/downloads/spigot';

        private const FLOODGATE = 'https://download.geysermc.org/v2/projects/floodgate/versions/latest/builds/latest/downloads/spigot';

        private const GEYSER_CONFIG = 'plugins/Geyser-Spigot/config.yml';

        private static function files(Server $server): DaemonFileRepository
        {
            return app(DaemonFileRepository::class)->setServer($server);
        }

        /** @return array<int, string> names in a folder of the server, [] when it is not there */
        private static function names(Server $server, string $folder): array
        {
            try {
                return array_values(array_filter(array_map(fn ($f) => (string) ($f['name'] ?? ''), self::files($server)->getDirectory($folder))));
            } catch (\Throwable) {
                return [];
            }
        }

        /** Where the "bedrock:" part of Geyser's settings starts and ends: [start, length], or null. */
        private static function bedrockPart(string $yaml): ?array
        {
            if (! preg_match('/^bedrock:[^\n]*\n/m', $yaml, $m, PREG_OFFSET_CAPTURE)) {
                return null;
            }
            $start = $m[0][1] + strlen($m[0][0]);
            // the part ends at the next line that starts a new top-level setting
            $length = preg_match('/^[A-Za-z0-9_"\'-]/m', $yaml, $n, PREG_OFFSET_CAPTURE, $start) ? $n[0][1] - $start : strlen($yaml) - $start;

            return [$start, $length];
        }

        /** The "bedrock:" part of Geyser's settings: [port, uses the Java port?], or null. */
        public static function readGeyser(string $yaml): ?array
        {
            $yaml = str_replace("\r\n", "\n", $yaml);
            $part = self::bedrockPart($yaml);
            if ($part === null) {
                return null;
            }
            $text = substr($yaml, $part[0], $part[1]);
            $port = preg_match('/^[ \t]+port:\s*["\']?(\d{1,5})/m', $text, $p) ? (int) $p[1] : 19132;
            $clone = (bool) preg_match('/^[ \t]+clone-remote-port:\s*["\']?true/mi', $text);

            return [$port, $clone];
        }

        /** The same settings text with Bedrock on the given port (and not on the Java port). */
        public static function geyserSetPort(string $yaml, int $port): ?string
        {
            $yaml = str_replace("\r\n", "\n", $yaml);
            $part = self::bedrockPart($yaml);
            if ($part === null) {
                return null;
            }
            $text = substr($yaml, $part[0], $part[1]);
            $count = 0;
            $text = (string) preg_replace('/^([ \t]+port:[ \t]*)["\']?\d{1,5}["\']?/m', '${1}'.$port, $text, 1, $count);
            if ($count !== 1) {
                $text = '  port: '.$port."\n".$text;
            }
            $text = (string) preg_replace('/^([ \t]+clone-remote-port:[ \t]*)["\']?(?:false|true)["\']?/mi', '${1}false', $text, 1, $count);
            if ($count !== 1) {
                $text = "  clone-remote-port: false\n".$text;
            }

            return substr($yaml, 0, $part[0]).$text.substr($yaml, $part[0] + $part[1]);
        }

        /**
         * The server's port for Bedrock: a second port it already has, or else a free one of this
         * machine is given to it (one per server, whatever its port limit says).
         */
        private static function bedrockAllocation(Server $server): int
        {
            $server->load('allocation', 'allocations');
            $java = self::port($server);
            $extra = $server->allocations->map(fn ($a) => (int) $a->port)->filter(fn ($p) => $p !== $java)->sort()->values();
            if ($extra->isNotEmpty()) {
                return (int) $extra->first();
            }

            return (int) DB::transaction(function () use ($server): int {
                $free = fn () => Allocation::query()->where('node_id', $server->node_id)->where('ip', $server->allocation->ip)->whereNull('server_id')->where('port', '!=', self::ROUTER_PORT);
                // the usual Bedrock numbers first, then from the top of the list
                $pick = $free()->whereBetween('port', [19132, 19139])->orderBy('port')->lockForUpdate()->first()
                    ?? $free()->orderByDesc('port')->lockForUpdate()->first();
                if ($pick === null) {
                    throw new DisplayException('There is no free port left for Bedrock. Please ask the owner of the panel.');
                }
                Allocation::query()->where('id', $pick->id)->whereNull('server_id')->update(['server_id' => $server->id, 'notes' => 'Bedrock (Geyser)']);

                return (int) $pick->port;
            });
        }

        // ---- Bedrock on Fabric and NeoForge servers ------------------------------------------
        //
        // There Geyser and Floodgate are mods, and a mod only loads on the Minecraft version it
        // was made for (a wrong one stops the whole server from starting). So the right files
        // are looked up at Modrinth for this server's loader and Minecraft version. Classic
        // Forge has no Geyser.

        /** plugin (Paper, Purpur, Spigot...), fabric, neoforge, forge, quilt, or null when unknown */
        private static function loader(Server $server, array $root): ?string
        {
            $egg = strtolower((string) ($server->egg->name ?? ''));
            if (in_array('bukkit.yml', $root, true)) {
                return 'plugin';
            }
            if (in_array('.quilt', $root, true) || in_array('quilt-server-launch.jar', $root, true)) {
                return 'quilt';
            }
            if (in_array('.fabric', $root, true) || in_array('fabric-server-launcher.properties', $root, true) || in_array('fabric-server-launch.jar', $root, true)) {
                return 'fabric';
            }
            if (in_array('libraries', $root, true)) {
                $net = self::names($server, '/libraries/net');
                if (in_array('neoforged', $net, true)) {
                    return 'neoforge';
                }
                if (in_array('minecraftforge', $net, true)) {
                    return 'forge';
                }
            }
            if (preg_match('/paper|purpur|spigot|folia|pufferfish/', $egg)) {
                return 'plugin';
            }
            foreach (['neoforge', 'fabric', 'quilt', 'forge'] as $name) {
                if (str_contains($egg, $name)) {
                    return $name;
                }
            }

            return null;
        }

        /**
         * The server's Minecraft version: Fabric and vanilla keep a folder "versions" once the
         * server has been started; NeoForge keeps libraries/net/minecraft/server from its install.
         */
        private static function gameVersion(Server $server): ?string
        {
            $ok = fn (array $names) => array_values(array_filter($names, fn ($n) => preg_match('/^\d+(\.\d+){1,2}$/', $n) === 1));
            $found = $ok(self::names($server, '/versions'));
            if ($found === []) {
                $found = $ok(self::names($server, '/libraries/net/minecraft/server'));
            }
            if ($found === []) {
                return null;
            }
            usort($found, 'version_compare');

            return end($found);
        }

        /** @return array{url: string, name: string, needs: array<int, string>}|null the newest file of a Modrinth project for that loader and version */
        private static function modrinthFile(string $project, string $loader, string $gameVersion): ?array
        {
            $r = Http::withHeaders(['User-Agent' => 'orion-subdomains/1.3'])->acceptJson()->timeout(12)
                ->get('https://api.modrinth.com/v2/project/'.rawurlencode($project).'/version', [
                    'loaders' => json_encode([$loader]), 'game_versions' => json_encode([$gameVersion]),
                ]);
            if (! $r->successful() || ! is_array($r->json())) {
                throw new \RuntimeException('Modrinth answered HTTP '.$r->status().' for '.$project);
            }
            foreach ($r->json() as $version) {
                $files = (array) ($version['files'] ?? []);
                $file = collect($files)->firstWhere('primary', true) ?? ($files[0] ?? null);
                $url = (string) ($file['url'] ?? '');
                $name = basename((string) ($file['filename'] ?? ''));
                if (! str_starts_with($url, 'https://cdn.modrinth.com/') || ! preg_match('/^[A-Za-z0-9._+-]+\.jar$/', $name)) {
                    continue;
                }
                $needs = [];
                foreach ((array) ($version['dependencies'] ?? []) as $d) {
                    if (($d['dependency_type'] ?? '') === 'required' && ! empty($d['project_id'])) {
                        $needs[] = (string) $d['project_id'];
                    }
                }

                return ['url' => $url, 'name' => $name, 'needs' => $needs];
            }

            return null;
        }

        /** Puts the Geyser and Floodgate mods (and what Geyser needs) into mods/. Returns where Geyser keeps its settings. */
        private static function installMods(Server $server, string $loader, string $gameVersion): string
        {
            $label = $loader === 'fabric' ? 'Fabric' : 'NeoForge';
            $geyser = self::modrinthFile('geyser', $loader, $gameVersion);
            if ($geyser === null) {
                throw new DisplayException('Geyser has no '.$label.' build for Minecraft '.$gameVersion.'. It is made for the newest Minecraft versions only; update the server on the Versions page, start it once, and try again.');
            }
            if (! in_array('mods', self::names($server, '/'), true)) {
                self::files($server)->createDirectory('mods', '/');
            }
            $have = array_map('strtolower', self::names($server, '/mods'));
            $want = [$geyser];
            foreach ($geyser['needs'] as $project) {
                $extra = self::modrinthFile($project, $loader, $gameVersion);
                if ($extra !== null) {
                    $want[] = $extra;
                }
            }
            $floodgate = self::modrinthFile('floodgate', $loader, $gameVersion);
            if ($floodgate !== null) {
                $want[] = $floodgate;
            }
            foreach ($want as $file) {
                // the same mod in another build is already there (fabric-api-..., floodgate-...)
                $prefix = strtolower((string) preg_replace('/[-_]?\d.*$/', '', $file['name']));
                $there = strlen($prefix) >= 4 && array_filter($have, fn ($n) => str_starts_with($n, $prefix)) !== [];
                if (! $there) {
                    self::files($server)->pull($file['url'], '/mods', ['filename' => $file['name'], 'foreground' => true]);
                }
            }

            return 'config/Geyser-'.$label.'/config.yml';
        }

        /** Puts the Geyser and Floodgate plugins into plugins/. Returns where Geyser keeps its settings. */
        private static function installPlugins(Server $server): string
        {
            if (! in_array('plugins', self::names($server, '/'), true)) {
                self::files($server)->createDirectory('plugins', '/');
            }
            self::files($server)->pull(self::finalUrl(self::GEYSER), '/plugins', ['filename' => 'Geyser-Spigot.jar', 'foreground' => true]);
            self::files($server)->pull(self::finalUrl(self::FLOODGATE), '/plugins', ['filename' => 'floodgate-spigot.jar', 'foreground' => true]);

            return self::GEYSER_CONFIG;
        }

        /** Writes Bedrock's port where Geyser will look for its settings, before its first start. An existing file is only changed. */
        private static function writeFirstConfig(Server $server, string $path, int $port): void
        {
            $parts = explode('/', $path);
            $file = array_pop($parts);
            $at = '';
            foreach ($parts as $folder) {
                if (! in_array($folder, self::names($server, $at === '' ? '/' : $at), true)) {
                    self::files($server)->createDirectory($folder, $at === '' ? '/' : $at);
                }
                $at .= '/'.$folder;
            }
            if (in_array($file, self::names($server, $at), true)) {
                $changed = self::geyserSetPort(self::files($server)->getContent($path, 512 * 1024), $port);
                if ($changed !== null) {
                    self::files($server)->putContent($path, $changed);
                }

                return;
            }
            self::files($server)->putContent($path, "bedrock:\n  port: ".$port."\n  clone-remote-port: false\n");
        }

        /** @return array<string, mixed> */
        private static function bedrock(Server $server): array
        {
            return Cache::remember('orion-subdomains:bedrock:'.$server->id, 45, function () use ($server): array {
                $server->load('allocation', 'allocations', 'egg');
                $javaPort = self::port($server);
                $ports = $server->allocations->pluck('port')->map(fn ($p) => (int) $p)->all();
                $base = ['state' => 'unknown', 'port' => null, 'java_port' => $javaPort, 'can_install' => false, 'loader' => null];
                try {
                    $root = array_values(array_filter(array_map(fn ($f) => (string) ($f['name'] ?? ''), self::files($server)->getDirectory('/'))));
                } catch (\Throwable) {
                    return $base; // the server is installing, or its machine did not answer
                }
                $base['loader'] = self::loader($server, $root);
                $base['can_install'] = in_array($base['loader'], ['plugin', 'fabric', 'neoforge'], true);

                $config = null;
                $jar = false;
                foreach (['plugins', 'config', 'mods'] as $folder) {
                    if (! in_array($folder, $root, true)) {
                        continue;
                    }
                    foreach (self::names($server, '/'.$folder) as $name) {
                        if (stripos($name, 'geyser') === false) {
                            continue;
                        }
                        if (str_ends_with(strtolower($name), '.jar')) {
                            $jar = true;
                        } elseif ($config === null && $folder !== 'mods') {
                            $config = $folder.'/'.$name.'/config.yml';
                        }
                    }
                }
                if ($config !== null) {
                    try {
                        $read = self::readGeyser(self::files($server)->getContent($config, 512 * 1024));
                    } catch (\Throwable) {
                        $read = null;
                    }
                    if ($read !== null) {
                        [$own, $clone] = $read;
                        $port = $clone ? $javaPort : $own;
                        $fine = $port !== $javaPort && in_array($port, $ports, true);

                        return ['state' => $fine ? 'ready' : 'needs_port', 'port' => $port, 'config' => $config] + $base;
                    }
                }

                return ['state' => $jar ? 'installed' : 'none'] + $base;
            });
        }

        /** Puts Geyser and Floodgate into the server's plugins folder and gives Bedrock its port. */
        public static function bedrockInstall(Request $request, Server $server): array
        {
            if (! self::mayEdit($request, $server)) {
                throw new DisplayException('Only the owner of this server can do this.');
            }
            Cache::forget('orion-subdomains:bedrock:'.$server->id);
            $now = self::bedrock($server);
            if ($now['state'] === 'unknown') {
                throw new DisplayException('The server\'s files could not be reached right now. Try again in a minute.');
            }
            if ($now['state'] !== 'none') {
                throw new DisplayException('Geyser is already on this server.');
            }
            if (! $now['can_install']) {
                throw new DisplayException('One-click Bedrock support is for Paper, Purpur, Spigot, Fabric and NeoForge servers. Geyser does not exist for classic Forge.');
            }
            $loader = (string) $now['loader'];
            $gameVersion = null;
            if ($loader !== 'plugin') {
                $gameVersion = self::gameVersion($server);
                if ($gameVersion === null) {
                    throw new DisplayException('Start the server once first, so its Minecraft version is known. Then press this again.');
                }
            }
            $limit = 'orion-subdomains:bedrock-install:'.$server->id;
            if (RateLimiter::tooManyAttempts($limit, 3)) {
                throw new DisplayException('Too many tries. Please wait an hour.');
            }
            RateLimiter::hit($limit, 3600);
            try {
                $config = $loader === 'plugin' ? self::installPlugins($server) : self::installMods($server, $loader, (string) $gameVersion);
            } catch (DisplayException $e) {
                throw $e;
            } catch (\Throwable $e) {
                Log::warning('orion-subdomains: could not install Geyser: '.$e->getMessage());
                throw new DisplayException('The files could not be downloaded right now. Please try again in a few minutes.');
            }
            // Bedrock's own port, written down before Geyser starts for the first time; Geyser
            // fills in everything else itself. If this part fails, the page offers it again.
            try {
                self::writeFirstConfig($server, $config, self::bedrockAllocation($server));
            } catch (DisplayException $e) {
                Log::warning('orion-subdomains: Geyser was added to server '.$server->id.' but it got no port: '.$e->getMessage());
            } catch (\Throwable $e) {
                Log::warning('orion-subdomains: Geyser was added to server '.$server->id.' but its port was not written: '.$e->getMessage());
            }
            Cache::forget('orion-subdomains:bedrock:'.$server->id);
            try {
                Activity::event('server:subdomain.bedrock-install')->log();
            } catch (\Throwable) {
                // the activity log must never break the request
            }

            return self::show($request, $server);
        }

        /** Gives Bedrock its own port and writes it into Geyser's settings. Needs a restart of the server. */
        public static function bedrockPort(Request $request, Server $server): array
        {
            if (! self::mayEdit($request, $server)) {
                throw new DisplayException('Only the owner of this server can do this.');
            }
            Cache::forget('orion-subdomains:bedrock:'.$server->id);
            $now = self::bedrock($server);
            if (empty($now['config'])) {
                throw new DisplayException('Geyser\'s settings were not found. Start the server once so Geyser writes them.');
            }
            $limit = 'orion-subdomains:bedrock-port:'.$server->id;
            if (RateLimiter::tooManyAttempts($limit, 6)) {
                throw new DisplayException('Too many tries. Please wait an hour.');
            }
            RateLimiter::hit($limit, 3600);
            $port = self::bedrockAllocation($server);
            try {
                $changed = self::geyserSetPort(self::files($server)->getContent($now['config'], 512 * 1024), $port);
                if ($changed === null) {
                    throw new \RuntimeException('no bedrock section');
                }
                self::files($server)->putContent($now['config'], $changed);
            } catch (\Throwable $e) {
                Log::warning('orion-subdomains: could not change Geyser\'s port setting: '.$e->getMessage());
                throw new DisplayException('Geyser\'s settings could not be changed right now. Please try again in a minute.');
            }
            Cache::forget('orion-subdomains:bedrock:'.$server->id);
            try {
                Activity::event('server:subdomain.bedrock-port')->property(['port' => $port])->log();
            } catch (\Throwable) {
                // the activity log must never break the request
            }

            return self::show($request, $server);
        }

        // ---- TCPShield --------------------------------------------------------------------------

        /** 'shield' (names go through TCPShield) or 'direct' (switched back by check()), per protected domain */
        private static function mode(string $domain): string
        {
            $m = is_readable(self::MODE) ? json_decode((string) file_get_contents(self::MODE), true) : null;

            return is_array($m) && (($m[$domain]['mode'] ?? '') === 'direct') ? 'direct' : 'shield';
        }

        private static function shielded(array $config): bool
        {
            return ($config['shield'] ?? '') !== '' && self::mode($config['domain']) === 'shield';
        }

        /** The entries a name needs: one CNAME to TCPShield, or the direct address + port entries. */
        private static function entries(array $config, string $host, string $ip, int $port): array
        {
            if (self::shielded($config)) {
                return [['type' => 'CNAME', 'name' => $host, 'content' => $config['shield'], 'ttl' => 300, 'proxied' => false,
                    'comment' => 'orion panel: a member server (through TCPShield)']];
            }

            return [
                ['type' => 'A', 'name' => $host, 'content' => $ip, 'ttl' => 300, 'proxied' => false, 'comment' => 'orion panel: a member server'],
                self::srvBody($host, $port),
            ];
        }

        /** What players type without TCPShield (Bedrock, or a member who wants the plain address). */
        private static function directAddress(Server $server): string
        {
            $server->loadMissing('allocation');
            $a = $server->allocation;

            return $a === null ? '' : (string) ($a->ip_alias ?: $a->ip);
        }

        /** The router's list: every name on a protected domain -> its server (orion's own: 127.0.0.1). */
        public static function writeRoutes(): void
        {
            try {
                $domains = array_filter(self::domains(), fn ($c) => $c['shield'] !== '');
                $map = [];
                if ($domains !== [] && Schema::hasTable(self::TABLE)) {
                    $rows = DB::table(self::TABLE . ' as d')->join('servers as s', 's.id', '=', 'd.server_id')
                        ->whereIn('d.domain', array_keys($domains))->whereNull('d.custom_host')
                        ->get(['d.name', 'd.domain', 'd.port', 's.id as sid', 's.node_id']);
                    $config = is_readable(self::CONFIG) ? json_decode((string) file_get_contents(self::CONFIG), true) : [];
                    $machines = is_array($config['machines'] ?? null) ? $config['machines'] : [];
                    foreach ($rows as $r) {
                        $ip = trim((string) ($machines[(string) $r->node_id] ?? ''));
                        $map[$r->name.'.'.$r->domain] = (filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '127.0.0.1').':'.(int) $r->port;
                    }
                }
                ksort($map);
                $json = json_encode(['default-server' => null, 'mappings' => (object) $map], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
                if (! is_dir(dirname(self::ROUTES))) {
                    return;
                }
                if (! is_readable(self::ROUTES) || file_get_contents(self::ROUTES) !== $json) {
                    file_put_contents(self::ROUTES, $json, LOCK_EX);
                }
            } catch (\Throwable $e) {
                Log::warning('orion-subdomains: could not write the router list: '.$e->getMessage());
            }
        }

        /**
         * Through the router every player comes from one address; Paper's "connection-throttle" would
         * then turn away a second player joining within 4 seconds. Switched off in bukkit.yml (from the
         * next restart). Best effort: other server types have no such setting.
         */
        private static function noThrottle(Server $server): void
        {
            try {
                $files = self::files($server);
                $yml = (string) $files->getContent('bukkit.yml');
                $new = preg_replace('/^(\s*connection-throttle:\s*)\d+\s*$/m', '10', $yml, 1);
                if (is_string($new) && $new !== $yml) {
                    $files->putContent('bukkit.yml', $new);
                }
            } catch (\Throwable) {
                // no bukkit.yml (not a Paper/Spigot server, or never started): nothing to do
            }
        }

        /** Minecraft status ping: true when a server answered. $name is what a player would type. */
        public static function answers(string $host, int $port, string $name): bool
        {
            $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
            if (! filter_var($ip, FILTER_VALIDATE_IP)) {
                return false;
            }
            $socket = @fsockopen($ip, $port, $errno, $errstr, 4);
            if ($socket === false) {
                return false;
            }
            try {
                stream_set_timeout($socket, 4);
                $v = function (int $n): string { $o = ''; do { $b = $n & 0x7F; $n >>= 7; if ($n) { $b |= 0x80; } $o .= chr($b); } while ($n); return $o; };
                $hello = $v(0).$v(767).$v(strlen($name)).$name.pack('n', 25565).$v(1);
                fwrite($socket, $v(strlen($hello)).$hello.$v(1).chr(0));
                $got = '';
                while (! feof($socket) && strlen($got) < 65536) {
                    $chunk = fread($socket, 8192);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $got .= $chunk;
                    if (str_contains($got, '"version"') && substr_count($got, '{') <= substr_count($got, '}')) {
                        break;
                    }
                }

                return str_contains($got, '"version"');
            } finally {
                fclose($socket);
            }
        }

        /** A line in the owner's Discord alerts channel (the same one the care jobs use). */
        private static function tell(string $text): void
        {
            try {
                $c = is_readable('/app/var/orion-notify.json') ? json_decode((string) file_get_contents('/app/var/orion-notify.json'), true) : null;
                $url = (string) ($c['discord_webhook'] ?? '');
                if (str_starts_with($url, 'https://')) {
                    Http::timeout(10)->post($url, ['content' => $text, 'allowed_mentions' => ['parse' => []]]);
                }
            } catch (\Throwable) {
                // an alert must never break the check
            }
        }

        /** Every 5 minutes (panel scheduler): keeps the router's list right and TCPShield honest. */
        public static function check(): void
        {
            self::writeRoutes();
            $all = self::domains();
            foreach ($all as $config) {
                if ($config['shield'] === '' || ! Schema::hasTable(self::TABLE)) {
                    continue;
                }
                $rows = DB::table(self::TABLE . ' as d')->join('servers as s', 's.id', '=', 'd.server_id')
                    ->where('d.domain', $config['domain'])->whereNull('d.custom_host')->whereNull('s.status')
                    ->orderByDesc('d.updated_at')->limit(6)->get(['d.name', 'd.port', 's.id as sid']);
                // a server that answers directly is the yardstick; none running: nothing to learn this time
                $test = null;
                foreach ($rows as $r) {
                    $server = Server::query()->find($r->sid);
                    if ($server !== null && self::answers(self::ipFor($server, $config['ip']), (int) $r->port, $r->name.'.'.$config['domain'])) {
                        $test = $r;
                        break;
                    }
                }
                if ($test === null) {
                    continue;
                }
                $ok = self::answers($config['shield'], 25565, $test->name.'.'.$config['domain']);
                $m = is_readable(self::MODE) ? (array) json_decode((string) file_get_contents(self::MODE), true) : [];
                $st = (array) ($m[$config['domain']] ?? []);
                $mode = ($st['mode'] ?? 'shield') === 'direct' ? 'direct' : 'shield';
                $st['fails'] = $ok ? 0 : (int) ($st['fails'] ?? 0) + 1;
                $st['wins'] = $ok ? (int) ($st['wins'] ?? 0) + 1 : 0;
                $st['checked_at'] = now()->toDateTimeString();
                $switch = ($mode === 'shield' && $st['fails'] >= 3) ? 'direct' : (($mode === 'direct' && $st['wins'] >= 3) ? 'shield' : null);
                if ($switch !== null) {
                    $st['mode'] = $switch;
                    $st['since'] = now()->toDateTimeString();
                    $st['fails'] = 0;
                    $st['wins'] = 0;
                }
                $m[$config['domain']] = $st + ['mode' => $mode];
                @file_put_contents(self::MODE, json_encode($m, JSON_PRETTY_PRINT)."\n", LOCK_EX);
                if ($switch !== null) {
                    $moved = self::remake($config);
                    Log::warning('orion-subdomains: '.$config['domain'].' switched to '.$switch.' ('.$moved.' names).');
                    self::tell($switch === 'direct'
                        ? 'Orion: TCPShield stopped answering for **'.$config['domain'].'** (down, or the free 1 TB of this month is used up). Its '.$moved.' names now point straight at orion, so players can still join, without the extra protection. It switches back by itself when TCPShield works again.'
                        : 'Orion: TCPShield works again for **'.$config['domain'].'**. Its '.$moved.' names go through it again.');
                }
            }
        }

        /** Makes every name of a domain again in the current mode. Returns how many were made. */
        private static function remake(array $config): int
        {
            $done = 0;
            $rows = DB::table(self::TABLE)->where('domain', $config['domain'])->whereNull('custom_host')->get();
            foreach ($rows as $row) {
                $server = Server::query()->find($row->server_id);
                if ($server === null) {
                    continue;
                }
                $host = $row->name.'.'.$config['domain'];
                self::drop($config, $row->a_record, $row->srv_record);
                $ids = [];
                foreach (self::entries($config, $host, self::ipFor($server, $config['ip']), (int) $row->port) as $body) {
                    try {
                        $r = self::cloudflare($config)->post('dns_records', $body);
                        if ($r->successful()) {
                            $ids[] = (string) $r->json('result.id');
                        } else {
                            Log::warning('orion-subdomains: could not remake '.$host.': '.self::why($r));
                        }
                    } catch (\Throwable $e) {
                        Log::warning('orion-subdomains: could not remake '.$host.': '.$e->getMessage());
                    }
                }
                DB::table(self::TABLE)->where('id', $row->id)->update(['a_record' => $ids[0] ?? null, 'srv_record' => $ids[1] ?? null, 'updated_at' => now()]);
                $done++;
            }

            return $done;
        }

        /** Names whose server no longer exists (a delete that Cloudflare missed) are taken out. */
        private static function sweep(array $domains): void
        {
            try {
                $orphans = DB::table(self::TABLE)->whereNotIn('server_id', DB::table('servers')->select('id'))->limit(20)->get();
                foreach ($orphans as $row) {
                    self::drop($domains[$row->domain] ?? null, $row->a_record, $row->srv_record);
                    DB::table(self::TABLE)->where('id', $row->id)->delete();
                }
            } catch (\Throwable $e) {
                Log::warning('orion-subdomains: sweep failed: '.$e->getMessage());
            }
        }
    }
}
