<?php

// Orion Hosting version 2.6: a member's own domain for a website or bot dashboard ("reverse proxy").
//
// The member types a domain they own and picks one of their server's ports. Once the domain points at
// the machine, the machine's web server (Caddy) answers on it with HTTPS and passes everything on to
// that port. One domain per server on a free plan, more on a paid one (settings proxy_free_max,
// proxy_paid_max). Only the member's OWN domain: never one of ours (annie.monster, annie.dpdns.org,
// orionmc.dpdns.org, joinmc.dpdns.org), so a member's website never sits on the host's own names.
// The helper "orion-proxy" (hosting/proxy/) runs on a machine whose web ports are open to everyone.
// Since version 2.7 domains of servers on a machine without the helper are answered by a machine
// that has it, which passes the traffic on to the other machine's public address (setting proxy_hosts). Every server can have it, plan or not.
// Members use it inside the panel: a server's "Website domain" page (frontend/dist/domain.js).
//
//   member:  GET  /servers/{id}/proxy                 the page's data
//            POST /servers/{id}/proxy {action: add|check|remove, ...}
//   machine: GET /orion-hosting/sleep/proxies?node=N  (what should exist on that machine)
//            GET /orion-hosting/sleep/proxy-done?id=&state=live|setting|failed&note=

use App\Models\Node;
use App\Models\Server;
use App\Exceptions\DisplayException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;

final class OrionHostingProxy
{
    public const TABLE = 'orion_hosting_proxies';

    /** Our own names: a member can never use them or anything under them. */
    private const OURS = ['annie.monster', 'annie.dpdns.org', 'orionmc.dpdns.org', 'joinmc.dpdns.org'];

    private const DOMAIN = '/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/';

    public static function ready(): void
    {
        if (Cache::get('orion-hosting:proxy-table') === 3) {
            return;
        }
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $t): void {
                $t->increments('id');
                $t->unsignedInteger('server_id')->index();
                $t->unsignedInteger('user_id');
                $t->string('domain', 253)->unique();
                $t->unsignedInteger('port');
                $t->string('state', 12)->default('dns');      // dns -> setting -> live (or failed)
                $t->string('note', 200)->default('');
                $t->timestamp('checked_at')->nullable();
                $t->timestamps();
            });
        }
        // version 2.7: the machine that answers for the domain (null = the server's own machine)
        if (! Schema::hasColumn(self::TABLE, 'front_node')) {
            Schema::table(self::TABLE, function (Blueprint $t): void {
                $t->unsignedInteger('front_node')->nullable();
            });
        }
        // version 2.8: a free address on one of our member domains = the Cloudflare record we made for it
        if (! Schema::hasColumn(self::TABLE, 'cf_record')) {
            Schema::table(self::TABLE, function (Blueprint $t): void {
                $t->string('cf_record', 40)->nullable();
            });
        }
        Cache::forever('orion-hosting:proxy-table', 3);
    }

    /**
     * The member domains free website addresses can go on (orionmc.dpdns.org, joinmc.dpdns.org), with
     * the Cloudflare login the Subdomain add-on keeps for them (/app/var/orion-subdomains.json).
     * Never Annie's domains: those are not in that file.
     *
     * @return array<string, array{token: string, zone: string}>
     */
    private static function freeDomains(): array
    {
        $file = '/app/var/orion-subdomains.json';
        $c = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;
        $out = [];
        foreach (is_array($c) && isset($c['domains']) && is_array($c['domains']) ? $c['domains'] : [] as $entry) {
            $domain = strtolower(trim((string) ($entry['base_domain'] ?? ''), ' .'));
            if (! empty($entry['cloudflare_token']) && ! empty($entry['zone_id']) && preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $domain)
                && ! in_array($domain, ['annie.monster', 'annie.dpdns.org'], true)) {
                $out[$domain] = ['token' => (string) $entry['cloudflare_token'], 'zone' => (string) $entry['zone_id']];
            }
        }

        return $out;
    }

    private static function cloudflare(array $config): \Illuminate\Http\Client\PendingRequest
    {
        return \Illuminate\Support\Facades\Http::withToken($config['token'])
            ->baseUrl('https://api.cloudflare.com/client/v4/zones/'.$config['zone'].'/')
            ->acceptJson()->asJson()->timeout(12);
    }

    /** Same name rules as the Subdomain page (its blocked names and words), so both stay alike. */
    private static function nameProblem(string $name): ?string
    {
        $file = '/app/extensions/orion-subdomains/backend/OrionSubdomains.php';
        if (! class_exists('OrionSubdomains') && is_readable($file)) {
            require_once $file;
        }
        if (class_exists('OrionSubdomains')) {
            return \OrionSubdomains::objection($name);
        }

        return preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $name) && strlen($name) >= 3 && strlen($name) <= 24
            ? null : 'Use 3 to 24 small letters, digits and single dashes.';
    }

    /** Takes the Cloudflare record of a free address away again (missing is fine). */
    private static function dropRecord(object $p): void
    {
        if (empty($p->cf_record)) {
            return;
        }
        foreach (self::freeDomains() as $base => $config) {
            if (str_ends_with((string) $p->domain, '.'.$base)) {
                try {
                    $r = self::cloudflare($config)->delete('dns_records/'.$p->cf_record);
                    if (! $r->successful() && $r->status() !== 404) {
                        Log::warning('orion-hosting: could not delete the record of '.$p->domain.': '.($r->json('errors.0.message') ?? $r->status()));
                    }
                } catch (\Throwable $e) {
                    Log::warning('orion-hosting: could not delete the record of '.$p->domain.': '.$e->getMessage());
                }
            }
        }
    }

    private static function alive(int $node): bool
    {
        $seen = self::seen($node);

        return $seen !== null && $seen < 300;
    }

    /**
     * The machine that answers for a server's domains: its own when the helper runs there,
     * otherwise the first machine that has the helper, which passes the traffic on.
     */
    public static function front(Server $server): ?Node
    {
        if (self::alive((int) $server->node_id)) {
            return Node::query()->find($server->node_id);
        }
        foreach (Node::query()->orderBy('id')->get() as $node) {
            if (self::alive((int) $node->id)) {
                return $node;
            }
        }

        return null;
    }

    /** Where the front machine sends the traffic: itself, or the server machine's public address. */
    private static function host(int $serverNode, int $frontNode): string
    {
        if ($serverNode === $frontNode) {
            return '127.0.0.1';
        }
        foreach (preg_split('/[\s,;]+/', (string) OrionHosting::setting('proxy_hosts')) ?: [] as $pair) {
            if (preg_match('/^(\d+)=(\d{1,3}(?:\.\d{1,3}){3})$/', trim($pair), $m) && (int) $m[1] === $serverNode) {
                return $m[2];
            }
        }
        $node = Node::query()->find($serverNode);
        foreach ($node ? self::addresses($node) : [] as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return $ip;
            }
        }

        return '';
    }

    /** Owner of the server, or a panel admin. */
    private static function reach(Request $request, string $identifier): Server
    {
        $user = $request->user();
        $server = Server::query()->where('uuidShort', $identifier)->first();
        if ($server === null || ((int) $server->owner_id !== (int) $user->id && ! $user->root_admin)) {
            throw new DisplayException($server !== null && OrionHostingShare::sharedWith((int) $server->id, (int) $user->id)
                ? 'Only the owner of this server can change its website domains.'
                : 'That server was not found.');
        }

        return $server;
    }

    /** Seconds since the helper on that machine last asked, or null. */
    public static function seen(int $node): ?int
    {
        $at = Cache::get('orion-hosting:proxy-helper:'.$node);

        return $at ? time() - (int) $at : null;
    }

    /** Free plans: proxy_free_max. Paid plans and servers made by hand in the panel: proxy_paid_max. */
    private static function max(?object $row): int
    {
        return $row === null || (float) $row->price > 0
            ? max(0, (int) OrionHosting::setting('proxy_paid_max'))
            : max(0, (int) OrionHosting::setting('proxy_free_max'));
    }

    /** The machine's public address(es), from its panel name. */
    private static function addresses(Node $node): array
    {
        return Cache::remember('orion-hosting:node-ips:'.$node->id, 600, fn () => array_values(array_filter((array) @gethostbynamel((string) $node->fqdn))));
    }

    private static function ports(Server $server): array
    {
        return DB::table('allocations')->where('server_id', $server->id)->orderBy('port')->pluck('port')->map(fn ($p) => (int) $p)->all();
    }

    /** For the "Website domain" page in the panel. */
    public static function summary(Server $server, ?object $row): array
    {
        self::ready();
        $front = self::front($server);
        $on = OrionHosting::on('proxy_on') && $front !== null && self::host((int) $server->node_id, (int) $front->id) !== '';
        $why = ! OrionHosting::on('proxy_on') ? 'Website domains are switched off right now.' : 'Not available right now. Try again in a few minutes.';
        $where = function (?int $nodeId) use ($server): array {
            $node = Node::query()->find($nodeId ?: $server->node_id);

            return $node ? [(string) $node->fqdn, self::addresses($node)[0] ?? ''] : ['', ''];
        };
        [$target, $ip] = $front ? [(string) $front->fqdn, self::addresses($front)[0] ?? ''] : ['', ''];

        return [
            'on' => $on,
            'why' => $on ? '' : $why,
            'max' => self::max($row),
            'target' => $target,
            'ip' => $ip,
            'ports' => self::ports($server),
            'free' => array_keys(self::freeDomains()),
            'list' => DB::table(self::TABLE)->where('server_id', $server->id)->orderBy('id')->get()
                ->map(function ($p) use ($where) {
                    [$t, $i] = $where($p->front_node !== null ? (int) $p->front_node : null);

                    return ['id' => (int) $p->id, 'domain' => $p->domain, 'port' => (int) $p->port, 'state' => $p->state, 'note' => $p->note, 'url' => 'https://'.$p->domain, 'target' => $t, 'ip' => $i];
                })->all(),
        ];
    }

    /** GET /servers/{id}/proxy */
    public static function show(Request $request, string $identifier): JsonResponse
    {
        OrionHosting::ready();
        $server = self::reach($request, $identifier);
        $row = DB::table(OrionHosting::SERVERS)->where('server_id', $server->id)->first();

        return new JsonResponse(['ok' => true, 'proxy' => self::summary($server, $row)]);
    }

    /** "https://App.Example.com/x" -> "app.example.com", or an explanation of what is wrong. */
    public static function clean(string $typed): string
    {
        $d = strtolower(trim($typed));
        $d = (string) preg_replace('#^[a-z]+://#', '', $d);
        $d = rtrim(explode('/', $d)[0], '.');
        $d = explode(':', $d)[0];
        if ($d === '' || filter_var($d, FILTER_VALIDATE_IP) || ! preg_match(self::DOMAIN, $d)) {
            throw new DisplayException('Type a domain like app.example.com (no http://, no path).');
        }
        $ours = self::OURS;
        $ours[] = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
        foreach (Node::query()->pluck('fqdn') as $fqdn) {
            $ours[] = strtolower((string) $fqdn);
        }
        foreach (array_filter($ours) as $o) {
            if ($d === $o || str_ends_with($d, '.'.$o)) {
                throw new DisplayException('That is one of our own names. Use a domain you own.');
            }
        }

        return $d;
    }

    /** POST /servers/{id}/proxy */
    public static function member(Request $request, string $identifier): JsonResponse
    {
        OrionHosting::ready();
        $server = self::reach($request, $identifier);
        $row = DB::table(OrionHosting::SERVERS)->where('server_id', $server->id)->first();
        $key = 'orion-hosting:proxy:'.$request->user()->id;
        if (RateLimiter::tooManyAttempts($key, 20)) {
            throw new DisplayException('Too many tries. Wait a minute.');
        }
        RateLimiter::hit($key, 60);
        $summary = self::summary($server, $row);
        $action = (string) $request->input('action');

        if ($action === 'add') {
            if (! $summary['on']) {
                throw new DisplayException($summary['why']);
            }
            if (count($summary['list']) >= $summary['max']) {
                throw new DisplayException($summary['max'] === 0 ? 'This plan has no own domains.' : 'This plan allows '.$summary['max'].' domain'.($summary['max'] === 1 ? '' : 's').'. Remove one first.');
            }
            $domain = self::clean((string) $request->input('domain'));
            $port = (int) $request->input('port');
            if (! in_array($port, $summary['ports'], true)) {
                throw new DisplayException('Pick one of this server\'s ports.');
            }
            if (DB::table(self::TABLE)->where('domain', $domain)->exists()) {
                throw new DisplayException('That domain is already in use on Orion.');
            }
            $front = self::front($server);
            $id = DB::table(self::TABLE)->insertGetId([
                'server_id' => $server->id, 'user_id' => $request->user()->id, 'domain' => $domain, 'port' => $port,
                'state' => 'dns', 'note' => '', 'front_node' => $front ? (int) $front->id : null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            Log::info('orion-hosting: '.$request->user()->username.' added the domain '.$domain.' to "'.$server->name.'" (port '.$port.').');
            self::check((int) $id);
        } elseif ($action === 'free') {
            // version 2.8: a free address like mybot.orionmc.dpdns.org; we make its record ourselves
            if (! $summary['on']) {
                throw new DisplayException($summary['why']);
            }
            if (count($summary['list']) >= $summary['max']) {
                throw new DisplayException($summary['max'] === 0 ? 'This server has no website domains.' : 'This server can have '.$summary['max'].' domain'.($summary['max'] === 1 ? '' : 's').'. Remove one first.');
            }
            $domains = self::freeDomains();
            $base = strtolower((string) $request->input('base'));
            if (! isset($domains[$base])) {
                throw new DisplayException('Pick one of the offered domains.');
            }
            $name = strtolower(trim((string) $request->input('name')));
            if (($problem = self::nameProblem($name)) !== null) {
                throw new DisplayException($problem);
            }
            $port = (int) $request->input('port');
            if (! in_array($port, $summary['ports'], true)) {
                throw new DisplayException('Pick one of this server\'s ports.');
            }
            $domain = $name.'.'.$base;
            $front = self::front($server);
            $ip = $front ? (self::addresses($front)[0] ?? '') : '';
            if ($front === null || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                throw new DisplayException('Not available right now. Try again in a few minutes.');
            }
            if (DB::table(self::TABLE)->where('domain', $domain)->exists()) {
                throw new DisplayException($domain.' is taken. Try another name.');
            }
            $cf = self::cloudflare($domains[$base]);
            $taken = $cf->get('dns_records', ['name' => $domain, 'per_page' => 5]);
            if (! $taken->successful()) {
                throw new DisplayException('Could not reach the name service. Try again in a minute.');
            }
            if (count((array) $taken->json('result')) > 0) {
                throw new DisplayException($domain.' is taken. Try another name.');
            }
            $made = $cf->post('dns_records', ['type' => 'A', 'name' => $domain, 'content' => $ip, 'ttl' => 300, 'proxied' => false, 'comment' => 'orion panel: member website']);
            if (! $made->successful()) {
                Log::warning('orion-hosting: could not make the record of '.$domain.': '.($made->json('errors.0.message') ?? $made->status()));
                throw new DisplayException('Could not make the address. Try again in a minute.');
            }
            DB::table(self::TABLE)->insert([
                'server_id' => $server->id, 'user_id' => $request->user()->id, 'domain' => $domain, 'port' => $port,
                'state' => 'setting', 'note' => 'Getting the HTTPS certificate (about a minute).', 'front_node' => (int) $front->id,
                'cf_record' => (string) $made->json('result.id'), 'checked_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            Log::info('orion-hosting: '.$request->user()->username.' took the free address '.$domain.' for "'.$server->name.'" (port '.$port.').');
        } elseif ($action === 'check') {
            $p = DB::table(self::TABLE)->where('id', (int) $request->input('id'))->where('server_id', $server->id)->first();
            if ($p === null) {
                throw new DisplayException('That domain was not found.');
            }
            self::check((int) $p->id);
        } elseif ($action === 'remove') {
            $p = DB::table(self::TABLE)->where('id', (int) $request->input('id'))->where('server_id', $server->id)->first();
            if ($p !== null) {
                self::dropRecord($p);
                DB::table(self::TABLE)->where('id', $p->id)->delete();
            }
        } else {
            throw new DisplayException('Unknown action.');
        }

        return new JsonResponse(['ok' => true, 'proxy' => self::summary($server, $row)]);
    }

    /** Does the domain point at the server's machine? Then the helper sets it up. */
    public static function check(int $id): void
    {
        $p = DB::table(self::TABLE)->where('id', $id)->first();
        $server = $p ? Server::query()->find($p->server_id) : null;
        $node = $server ? Node::query()->find($p->front_node ?? $server->node_id) : null;
        if ($p === null || $node === null) {
            return;
        }
        $want = self::addresses($node);
        $have = [];
        foreach ((array) @dns_get_record($p->domain, DNS_A) as $r) {
            if (isset($r['ip'])) {
                $have[] = $r['ip'];
            }
        }
        if ($have === []) {
            $have = array_values(array_filter((array) @gethostbynamel($p->domain)));
        }
        $have = array_values(array_unique($have));
        $good = $have !== [] && $want !== [] && array_diff($have, $want) === [];
        if ($good) {
            $state = in_array($p->state, ['live', 'setting'], true) ? $p->state : 'setting';
            $note = $state === 'live' ? '' : 'Getting the HTTPS certificate (about a minute).';
        } else {
            $state = 'dns';
            $note = $have === []
                ? 'The domain does not point anywhere yet. It can take a few minutes after adding the record.'
                : 'It points to '.implode(', ', array_slice($have, 0, 3)).' instead of '.implode(', ', $want).'. With Cloudflare, set the record to "DNS only" (grey cloud).';
        }
        DB::table(self::TABLE)->where('id', $id)->update(['state' => $state, 'note' => mb_substr($note, 0, 200), 'checked_at' => now(), 'updated_at' => now()]);
    }

    /** Every 15 minutes: domains still waiting are checked again (for 3 days). */
    public static function sweep(): void
    {
        self::ready();
        foreach (DB::table(self::TABLE)->where('state', 'dns')->where('created_at', '>=', now()->subDays(3))->pluck('id') as $id) {
            try {
                self::check((int) $id);
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: domain check failed: '.$e->getMessage());
            }
        }
    }

    /** The machine door (key checked in OrionHostingSleep::api). */
    public static function machine(Request $request, string $what): JsonResponse
    {
        self::ready();
        if ($what === 'proxies') {
            $node = (int) $request->query('node', 0);
            Cache::put('orion-hosting:proxy-helper:'.$node, time(), 3600);
            $list = DB::table(self::TABLE)->join('servers', 'servers.id', '=', self::TABLE.'.server_id')
                ->whereRaw('COALESCE('.self::TABLE.'.front_node, servers.node_id) = ?', [$node])
                ->whereIn(self::TABLE.'.state', ['setting', 'live', 'failed'])
                ->whereExists(fn ($q) => $q->from('allocations')->whereColumn('allocations.server_id', self::TABLE.'.server_id')->whereColumn('allocations.port', self::TABLE.'.port'))
                ->get([self::TABLE.'.id', self::TABLE.'.domain', self::TABLE.'.port', self::TABLE.'.state', 'servers.uuidShort as server', 'servers.node_id as server_node'])
                ->map(fn ($p) => ['id' => (int) $p->id, 'domain' => $p->domain, 'port' => (int) $p->port, 'state' => $p->state, 'server' => $p->server, 'host' => self::host((int) $p->server_node, $node)])
                ->filter(fn ($p) => $p['host'] !== '')->values()->all();

            return new JsonResponse(['on' => OrionHosting::on('proxy_on'), 'proxies' => $list]);
        }
        // proxy-done: what the helper found
        $state = in_array($request->query('state'), ['live', 'setting', 'failed'], true) ? (string) $request->query('state') : 'failed';
        $note = mb_substr((string) $request->query('note', ''), 0, 200);
        DB::table(self::TABLE)->where('id', (int) $request->query('id'))->whereIn('state', ['setting', 'live', 'failed'])
            ->update(['state' => $state, 'note' => $state === 'live' ? '' : $note, 'updated_at' => now()]);

        return new JsonResponse(['ok' => true]);
    }

    public static function forget(int $serverId): void
    {
        foreach (DB::table(self::TABLE)->where('server_id', $serverId)->get() as $p) {
            self::dropRecord($p);
        }
        DB::table(self::TABLE)->where('server_id', $serverId)->delete();
    }

    /** version 2.9: the SFTP address a server's Settings page shows, when one is set for its machine (setting sftp_hosts). */
    public static function sftpHost(int $node): string
    {
        foreach (preg_split('/[\s,;]+/', (string) OrionHosting::setting('sftp_hosts')) ?: [] as $pair) {
            if (preg_match('/^(\d+)=([a-z0-9.-]+\.[a-z]{2,}|\d{1,3}(?:\.\d{1,3}){3})$/i', trim($pair), $m) && (int) $m[1] === $node) {
                return strtolower($m[2]);
            }
        }

        return '';
    }

    public static function settingsPart(): string
    {
        $field = [OrionHostingAdmin::class, 'field'];
        $pills = '';
        foreach (Node::query()->orderBy('id')->get(['id', 'name']) as $node) {
            $seen = self::seen((int) $node->id);
            $pills .= '<span class="pill '.($seen !== null && $seen < 300 ? 'ok' : 'bad').'">helper on '.htmlspecialchars((string) $node->name).': '.($seen === null ? 'not installed' : ($seen < 300 ? 'answering' : 'not answering')).'</span> ';
        }
        $count = Schema::hasTable(self::TABLE) ? DB::table(self::TABLE)->count() : 0;

        return OrionHostingAdminMore::group('set-proxy', 'Own domains (websites)', 'Members open a website or bot dashboard on their server at a domain they own, with HTTPS. Only their own domains, never ours. Only on machines with the helper.',
            '<p>'.$pills.($count ? '<span class="pill">'.$count.' domain'.($count === 1 ? '' : 's').' added</span>' : '').'</p>'
            .OrionHostingAdminMore::sw('Own domains are on', 'Off: no new domains can be added. Ones already working keep working.', 'proxy_on', OrionHosting::on('proxy_on'))
            .'<div class="fields" style="margin-top:18px">'
            .$field('Domains per server, free plans', 'proxy_free_max', OrionHosting::setting('proxy_free_max'), 'number', 'min="0" max="10"')
            .$field('Domains per server, paid plans', 'proxy_paid_max', OrionHosting::setting('proxy_paid_max'), 'number', 'min="0" max="20"')
            .'</div>'
            .$field('Public addresses of machines without the helper (machine number=address)', 'proxy_hosts', OrionHosting::setting('proxy_hosts'), 'text', 'placeholder="1=203.0.113.10"')
            .$field('SFTP address shown to members (machine number=name)', 'sftp_hosts', OrionHosting::setting('sftp_hosts'), 'text', 'placeholder="1=sftp.example.com"')
            .'<p class="hint">A server\'s Settings page shows its SFTP address. By default that is the machine\'s own name. When that name goes through Cloudflare, which does not carry SFTP, list another name for the machine above (it must point straight at the machine, grey cloud).</p>'
            .'<p class="hint">Members find it inside the panel: open a server, then <b>Website domain</b>. Every server can use it: free plans get the first number, paid plans and servers made by hand the second. Servers on a machine without the helper are reached through a machine that has it, at the address above.</p>'
            .'<details><summary>The helper</summary><p class="hint" style="margin-top:8px">It runs on a game machine (<code>systemctl status orion-proxy</code>) and writes one file per domain into <code>/etc/caddy/orion-proxies/</code>. To add it to another machine whose ports 80 and 443 are open to everyone: copy the folder <code>hosting/proxy</code> there and run <code>sudo sh install-proxy.sh</code> (the machine needs the sleep helper\'s <code>/etc/orion-sleep.json</code>). Not on a machine whose web ports only take Cloudflare.</p></details>');
    }
}
