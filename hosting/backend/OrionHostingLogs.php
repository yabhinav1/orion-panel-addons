<?php

use App\Exceptions\DisplayException;
use App\Models\Server;
use App\Repositories\Agent\DaemonFileRepository;
use App\Repositories\Agent\DaemonServerRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Orion Hosting (version 2.13): "Share log" on a server's Console page.
 *
 * A small button at the right end of the command box (put there by hooks/boot.php). One press gives a
 * link to the server's log that can be sent to a friend, to support or to an AI.
 *
 *   What is shared   Minecraft (and its proxies): logs/latest.log, the whole log since the last start.
 *                    Everything else (bots and so on): the last 100 lines of the console, which is all
 *                    the machine keeps.
 *   Hidden first     IP addresses, Discord bot tokens and webhook addresses, passwords inside database
 *                    addresses.
 *   Where it goes    A Minecraft log goes to mclo.gs, the public log site most Minecraft hosts use. If
 *                    mclo.gs does not answer, and for every other kind of server, the log is kept here
 *                    and shown on our own page: /log/ID (and /log/ID/raw as plain text).
 *   Our own page     Errors red, warnings yellow, numbered lines that can be linked to (#L120), what
 *                    software it is, how many problems, and "What we noticed": plain words for the
 *                    usual causes (out of memory, wrong Java, a missing plugin, a wrong bot token...).
 *   Kept             30 days, at most 20 per server, then deleted by the 15-minute job (sweep()).
 *
 * Who may press it: whoever may open that server's console (owner, admins, people it is shared with).
 */
final class OrionHostingLogs
{
    public const TABLE = 'orion_hosting_logs';
    public const KEEP_DAYS = 30;
    private const PER_SERVER = 20;
    private const FILE_MAX = 10485760;      // biggest latest.log that is read (10 MB, also what mclo.gs takes)
    private const OWN_LINES = 12000;        // most lines our own page keeps: the first 400 and the newest rest
    private const OWN_HEAD = 400;

    public static function ready(): void
    {
        if (Cache::get('orion-hosting:logs-table') === 1) {
            return;
        }
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $t): void {
                $t->string('id', 16)->primary();
                $t->unsignedInteger('server_id')->index();
                $t->unsignedInteger('user_id');
                $t->string('name', 191);            // the server's name when it was shared
                $t->string('source', 20);           // latest.log or console
                $t->unsignedInteger('lines');
                $t->longText('body');               // the text, packed (gzip, base64)
                $t->timestamp('created_at')->nullable()->index();
            });
        }
        Cache::forever('orion-hosting:logs-table', 1);
    }

    // ------------------------------------------------------------------ the button

    /** POST /servers/{id}/log: makes the link. Answers {url, where: "mclo.gs"|"orion", lines, source}. */
    public static function share(Request $request, string $identifier): JsonResponse
    {
        self::ready();
        $user = $request->user();
        $server = Server::query()->where('uuidShort', $identifier)->first();
        $allowed = false;
        if ($server !== null && $user !== null) {
            try {
                $allowed = (bool) $user->root_admin
                    || (int) $server->owner_id === (int) $user->id
                    || $user->can(\App\Models\Permission::ACTION_WEBSOCKET_CONNECT, $server)
                    || OrionHostingShare::sharedWith((int) $server->id, (int) $user->id);
            } catch (\Throwable) {
                $allowed = (bool) $user->root_admin || (int) $server->owner_id === (int) $user->id;
            }
        }
        if (! $allowed) {
            throw new DisplayException('That server was not found.');
        }
        $limit = 'orion-hosting:log-share:'.$server->id;
        if (RateLimiter::tooManyAttempts($limit, 6)) {
            throw new DisplayException('Too many log links in a short time. Wait a few minutes and try again.');
        }
        RateLimiter::hit($limit, 600);

        [$text, $source] = self::read($server);
        if (trim($text) === '') {
            throw new DisplayException('There is no log yet. Start the server once, then try again.');
        }
        $text = self::scrub($text);
        $lines = substr_count($text, "\n") + 1;

        if ($source === 'latest.log') {
            $url = self::mclogs($text);
            if ($url !== null) {
                return new JsonResponse(['url' => $url, 'where' => 'mclo.gs', 'lines' => $lines, 'source' => $source]);
            }
        }
        $id = self::keep($server, (int) $user->id, $text, $source);

        return new JsonResponse(['url' => url('/log/'.$id), 'where' => 'orion', 'lines' => $lines, 'source' => $source, 'days' => self::KEEP_DAYS]);
    }

    /** The server's log as text: [text, "latest.log"|"console"]. */
    private static function read(Server $server): array
    {
        // Minecraft, Velocity, BungeeCord: the log file since the last start
        try {
            $text = self::clean(app(DaemonFileRepository::class)->setServer($server)->getContent('/logs/latest.log', self::FILE_MAX));
            if (trim($text) !== '' && preg_match('/^\[\d\d:\d\d:\d\d[\] ]/m', $text)) {
                return [$text, 'latest.log'];
            }
        } catch (\Throwable) {
            // no such file, too big, or the machine did not answer: the console below
        }
        // Everything else: what the console shows (the machine keeps the last 100 lines)
        try {
            $response = app(DaemonServerRepository::class)->setServer($server)->getHttpClient()
                ->get(sprintf('/api/servers/%s/logs?size=100', $server->uuid));
            $data = json_decode((string) $response->getBody(), true);
            $out = [];
            foreach ((array) ($data['data'] ?? []) as $line) {
                $out[] = rtrim((string) $line, "\r\n");
            }

            return [self::clean(implode("\n", $out)), 'console'];
        } catch (\Throwable $e) {
            Log::info('orion-hosting: a server log could not be read: '.$e->getMessage());

            throw new DisplayException('The machine did not hand over the log just now. Try again in a minute.');
        }
    }

    /** Plain, valid text: no colour codes, no odd bytes, one kind of line end. */
    private static function clean(string $text): string
    {
        $text = preg_replace('/\x1B\[[0-9;?]*[ -\/]*[@-~]/', '', $text) ?? $text;      // terminal colours
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text) ?? $text;
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }

        return rtrim($text);
    }

    /** Hides what should not travel with a log. */
    public static function scrub(string $text): string
    {
        // IP addresses (four numbers up to 255, not part of a longer run of digits and dots like a version)
        // and not a four-part version number that says so ("version 1.21.4.1")
        $text = preg_replace_callback('/(\b(?:version|ver|v|build|release)[ :=]{0,2})?(?<![\d.])(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})(?![\d.]|-\w)/i', function (array $m): string {
            if ($m[1] !== '') {
                return $m[0];
            }
            foreach ([2, 3, 4, 5] as $i) {
                if ((int) $m[$i] > 255) {
                    return $m[0];
                }
            }
            if (in_array($m[0], ['127.0.0.1', '0.0.0.0'], true)) {
                return $m[0];
            }

            return '**.**.**.**';
        }, $text) ?? $text;
        $text = preg_replace('/\b[MNO][A-Za-z\d_-]{23,27}\.[A-Za-z\d_-]{6}\.[A-Za-z\d_-]{27,45}\b/', '[bot token hidden]', $text) ?? $text;
        $text = preg_replace('#(discord(?:app)?\.com/api/webhooks/)\d+/[A-Za-z\d_-]+#i', '$1[hidden]', $text) ?? $text;
        $text = preg_replace('#\b((?:mongodb(?:\+srv)?|mysql|mariadb|postgres(?:ql)?|redis|amqp)://[^:/@\s]+):[^@\s]+@#i', '$1:[hidden]@', $text) ?? $text;

        return $text;
    }

    /** Hands the log to mclo.gs. Returns its link, or null when that did not work. */
    private static function mclogs(string $text): ?string
    {
        try {
            $answer = Http::asForm()->withHeaders(['User-Agent' => 'orion-panel log share'])
                ->connectTimeout(6)->timeout(20)
                ->post('https://api.mclo.gs/1/log', ['content' => $text]);
            $url = (string) $answer->json('url', '');
            if ($answer->successful() && $answer->json('success') === true && preg_match('#^https://mclo\.gs/[A-Za-z0-9]{4,20}$#', $url)) {
                return $url;
            }
            Log::info('orion-hosting: mclo.gs did not take a log ('.$answer->status().'): '.substr((string) $answer->json('error', ''), 0, 120));
        } catch (\Throwable $e) {
            Log::info('orion-hosting: mclo.gs did not answer: '.$e->getMessage());
        }

        return null;
    }

    /** Keeps the log here for our own page. Returns its ID. */
    private static function keep(Server $server, int $userId, string $text, string $source): string
    {
        $lines = explode("\n", $text);
        if (count($lines) > self::OWN_LINES) {
            $cut = count($lines) - self::OWN_LINES;
            $lines = array_merge(
                array_slice($lines, 0, self::OWN_HEAD),
                ['', '        ... '.number_format($cut).' lines in the middle were left out ...', ''],
                array_slice($lines, -(self::OWN_LINES - self::OWN_HEAD))
            );
        }
        $id = Str::random(10);
        DB::table(self::TABLE)->insert([
            'id' => $id,
            'server_id' => $server->id,
            'user_id' => $userId,
            'name' => mb_substr((string) $server->name, 0, 191),
            'source' => $source,
            'lines' => count($lines),
            'body' => base64_encode((string) gzencode(implode("\n", $lines), 6)),
            'created_at' => now(),
        ]);
        // at most PER_SERVER per server: the oldest go
        $old = DB::table(self::TABLE)->where('server_id', $server->id)->orderByDesc('created_at')->orderByDesc('id')
            ->skip(self::PER_SERVER)->take(100)->pluck('id')->all();
        if ($old !== []) {
            DB::table(self::TABLE)->whereIn('id', $old)->delete();
        }

        return $id;
    }

    /** Deletes what is older than KEEP_DAYS (the 15-minute job in hooks/boot.php). */
    public static function sweep(): void
    {
        self::ready();
        DB::table(self::TABLE)->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
    }

    // ------------------------------------------------------------------ our own page

    /** GET /log/ID and /log/ID/raw (the door, OrionHostingGate.php, sends them here). */
    public static function page(Request $request, string $id, bool $raw): Response
    {
        self::ready();
        $row = DB::table(self::TABLE)->where('id', $id)->first();
        $text = null;
        if ($row !== null && strtotime((string) $row->created_at) >= time() - self::KEEP_DAYS * 86400) {
            $text = @gzdecode((string) base64_decode((string) $row->body, true));
        }
        $quiet = ['X-Robots-Tag' => 'noindex, nofollow', 'Cache-Control' => 'private, max-age=60', 'X-Content-Type-Options' => 'nosniff'];
        if (! is_string($text)) {
            if ($raw) {
                return new Response("This log link has expired or never existed.\n", 404, ['Content-Type' => 'text/plain; charset=UTF-8'] + $quiet);
            }

            return new Response(self::shell('Log not found', '<div class="gone"><h1>This log is gone</h1><p>The link has expired or never existed. Shared logs are kept for '.self::KEEP_DAYS.' days.</p><p>Open the server&rsquo;s Console page and press the share button next to the command box to make a new link.</p></div>', ''), 404, ['Content-Type' => 'text/html; charset=UTF-8'] + $quiet);
        }
        if ($raw) {
            $headers = ['Content-Type' => 'text/plain; charset=UTF-8'] + $quiet;
            if ($request->query('dl') !== null) {
                $headers['Content-Disposition'] = 'attachment; filename="log-'.$id.'.txt"';
            }

            return new Response($text, 200, $headers);
        }

        return new Response(self::render($row, $text), 200, ['Content-Type' => 'text/html; charset=UTF-8'] + $quiet);
    }

    /** What kind of line this is: "e" (error), "w" (warning) or "". A line that continues an error keeps its kind. */
    private static function level(string $line, string $before): string
    {
        if ($before !== '' && preg_match('/^(\s+(at |\.\.\. \d+ (more|common)|File "|\^)|Caused by:|\s{4,}\S)/', $line)) {
            return $before;
        }
        if (preg_match('~[/ ](ERROR|FATAL|SEVERE)\]|\b(ERROR|FATAL|SEVERE|CRITICAL)\b|^Traceback \(most recent call last\)|^[\w.$]*(Error|Exception)\b(:|$)|^npm ERR!|^Caused by:|UnhandledPromiseRejection|Exception in thread|Detected server process in a crashed state~', $line)) {
            return 'e';
        }
        if (preg_match('~[/ ]WARN(ING)?\]|\bWARN(ING)?\b|\b\w*Warning:|^npm WARN~', $line)) {
            return 'w';
        }

        return '';
    }

    /** The usual causes, in plain words: [pattern, title, what to do]. "%s" in the text is what the pattern caught. */
    private static function known(): array
    {
        return [
            ['/java\.lang\.OutOfMemoryError|Out of memory: true|JavaScript heap out of memory|^MemoryError|OOM ?killed/i', 'The server ran out of memory', 'It needed more memory than its plan gives. Remove heavy plugins or mods, lower the view distance, or move to a plan with more memory.'],
            ['/You need to agree to the EULA/i', 'The Minecraft EULA is not accepted yet', 'Open eula.txt on the Files page, change "eula=false" to "eula=true", save and start again.'],
            ['/UnsupportedClassVersionError|compiled by a more recent version of the Java Runtime|requires Java (\d+)|Unsupported Java detected/i', 'The wrong Java version is selected', 'This Minecraft version or one of its plugins needs a different Java. Change the Java version on the server\'s Startup page and start again.'],
            ['/FAILED TO BIND TO PORT|Address already in use|EADDRINUSE/i', 'The port is already in use', 'Something else is using that port, or the server is set to a port that is not its own. Use the port shown on the server\'s Network page.'],
            ['/No space left on device|exceeding the assigned disk space|not enough disk space|ENOSPC/i', 'The storage is full', 'Delete old backups, worlds or logs you do not need, or move to a plan with more storage.'],
            ['/Could not load \'?plugins[\/\\\\]([^\'\s]+)\'?/i', 'A plugin could not be loaded: %s', 'It is broken, made for another Minecraft version, or misses a plugin it depends on. The lines right below it say which.'],
            ['/Unknown(?:\/missing)? dependency ([\w.-]+)|UnknownDependencyException: (?:Unknown(?:\/missing)? dependency )?([\w.-]+)/i', 'A plugin is missing another plugin it needs: %s', 'Install that plugin too (same Minecraft version), then restart.'],
            ['/Error occurred while enabling (\S+)/i', 'The plugin %s failed to start', 'Check that it is the version for this Minecraft version, and look at the lines right below it for the reason.'],
            ['/Ambiguous plugin name [`\'"]?([\w.-]+)/i', 'The same plugin is there twice: %s', 'Delete the older copy from the plugins folder.'],
            ['/Incompatible mods? found|Mod resolution encountered an incompatible mod set|Missing or unsupported mandatory dependencies|requires .{1,60} of (?:mod )?[\'"]?fabric|Mod (\S+) requires/i', 'A mod is missing something it needs', 'The lines below say which mod and which version it wants. Add the missing mod, or use versions that match this Minecraft version.'],
            ['/This server requires (.{3,80}) installed on your client/i', 'A player was turned away: their game lacks the server\'s mods', 'Players need the same mods as the server (%s) to join. This is not a server fault.'],
            ['/Failed to verify username/i', 'A player with an unofficial (cracked) account was turned away', 'The server only takes official Minecraft accounts. That is the safe setting; change "online-mode" in server.properties only if you mean to.'],
            ['/was larger than I expected, found \d+ bytes extra whilst reading packet|Outdated (client|server)|lost connection: Internal Exception: io\.netty\.handler\.codec\.DecoderException/i', 'Odd connections that were dropped', 'Usually scanners that crawl the internet for Minecraft servers, or a player on another game version. They never got in. Harmless.'],
            ['/Can\'t keep up! Is the server overloaded/i', 'The server is lagging', 'It cannot keep up with the game. Fewer loaded chunks, entities and heavy farms help; so do a lower view distance or a plan with more CPU.'],
            ['/Exception in server tick loop|This crash report has been saved to|Encountered an unexpected exception/i', 'The server crashed', 'The first red block above this line usually names the plugin or mod that caused it.'],
            ['/Detected server process in a crashed state/i', 'The server stopped by itself', 'It was not stopped by anyone: the program ended or crashed. The last red lines before this say why.'],
            ['/Cannot find module \'([^\']+)\'/i', 'A package or file is missing: %s', 'If it is a package, add it to package.json and restart so it is installed. If it is your own file, check the name and folder (capital letters count).'],
            ['/ModuleNotFoundError: No module named \'([^\']+)\'/i', 'A Python package is missing: %s', 'Add it to requirements.txt and restart so it is installed.'],
            ['/TOKEN_INVALID|An invalid token was provided|Improper token has been passed|LoginFailure|401: Unauthorized/i', 'The bot\'s token is wrong', 'Copy the token again from the Discord Developer Portal (Bot, Reset Token) and put it in the bot\'s settings. Never post a token anywhere.'],
            ['/Used disallowed intents|PrivilegedIntentsRequired|DisallowedIntents/i', 'The bot asks for intents that are switched off', 'In the Discord Developer Portal open your bot, go to Bot and switch on the Privileged Gateway Intents it needs.'],
            ['/^(\w*SyntaxError|IndentationError): (.{0,80})/m', 'There is a mistake in the code: %s', 'The lines around it name the file and line number.'],
            ['/npm ERR! code (\S+)/i', 'Installing packages failed (%s)', 'Check package.json for a wrong name or version; the lines around it say which package.'],
        ];
    }

    /** What the log is from, read off its first lines: "Paper 1.21.4", "Fabric (Minecraft 1.21)", "Node.js", ... */
    private static function software(array $lines): string
    {
        $head = implode("\n", array_slice($lines, 0, 500));
        if (preg_match('/Loading Minecraft (\S+) with Fabric Loader (\S+)/', $head, $m)) {
            return 'Fabric, Minecraft '.$m[1];
        }
        if (preg_match('/NeoForge|net\.neoforged/', $head)) {
            return 'NeoForge'.(preg_match('/--fml\.mcVersion,? (\S+?)[,\]]/', $head, $m) ? ', Minecraft '.$m[1] : '');
        }
        if (preg_match('/MinecraftForge|ModLauncher running|Forge Mod Loader/', $head)) {
            return 'Forge'.(preg_match('/--fml\.mcVersion,? (\S+?)[,\]]/', $head, $m) ? ', Minecraft '.$m[1] : '');
        }
        if (preg_match('/This server is running (\w+) version (\S+)(?: \(MC: ([\d.]+)\))?/', $head, $m)) {
            return $m[1].' '.($m[3] ?? $m[2]);
        }
        if (preg_match('/Booting up Velocity (\S+)/', $head, $m)) {
            return 'Velocity '.$m[1];
        }
        if (preg_match('/Enabled (BungeeCord|Waterfall) version/', $head, $m)) {
            return $m[1];
        }
        if (preg_match('/Starting minecraft server version (\S+)/i', $head, $m)) {
            return 'Minecraft '.$m[1];
        }
        $all = implode("\n", array_slice($lines, -300));
        // no start-up lines in it (the log file starts anew at midnight): what the error lines give away
        if (preg_match('~\bat knot//|net\.fabricmc\.~', $text = implode("\n", array_slice($lines, 0, 3000)))) {
            return 'Fabric';
        }
        if (preg_match('~\bat (io\.papermc|org\.bukkit|com\.destroystokyo)\.~', $text)) {
            return 'Paper';
        }
        if (preg_match('~\bat (net\.neoforged)\.~', $text)) {
            return 'NeoForge';
        }
        if (preg_match('~\bat (net\.minecraftforge|cpw\.mods)\.~', $text)) {
            return 'Forge';
        }
        if (preg_match('/Node\.js (v[\d.]+)|node:internal|\bnpm (ERR|WARN|notice)|at .+ \(.+\.js:\d+:\d+\)/', $all, $m)) {
            return 'Node.js'.(! empty($m[1]) ? ' '.$m[1] : '');
        }
        if (preg_match('/Traceback \(most recent call last\)|File ".+\.py", line \d+|\bpip\b/', $all)) {
            return 'Python';
        }

        return '';
    }

    private static function render(object $row, string $text): string
    {
        $e = fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $lines = explode("\n", $text);
        $known = self::known();
        $found = [];        // index in $known => [line number, caught text]
        $errors = 0;
        $warnings = 0;
        $blocks = 0;        // runs of red lines
        $html = '';
        $before = '';
        foreach ($lines as $i => $line) {
            $n = $i + 1;
            $level = self::level($line, $before);
            // a new problem starts where the colour changes, or at a line with its own time stamp
            $fresh = $level !== '' && ($before !== $level || preg_match('/^\[?\d{2,4}[:-]\d\d/', $line) === 1);
            if ($level === 'e') {
                $errors++;
                if ($fresh) {
                    $blocks++;
                }
            } elseif ($level === 'w' && $fresh) {
                $warnings++;
            }
            foreach ($known as $k => $rule) {
                if (! isset($found[$k]) && preg_match($rule[0], $line, $m)) {
                    $caught = '';
                    foreach (array_slice($m, 1) as $part) {
                        if ($part !== '') {
                            $caught = $part;
                            break;
                        }
                    }
                    $found[$k] = [$n, $caught];
                }
            }
            $shown = $e($line);
            $shown = preg_replace('/^(\[(?:\d{4}-\d\d-\d\d )?\d\d:\d\d:\d\d(?:[.,]\d+)?\]|\d{4}-\d\d-\d\d[ T]\d\d:\d\d:\d\d(?:[.,]\d+)?Z?)/', '<i>$1</i>', $shown, 1) ?? $shown;
            $start = $fresh ? ' s' : '';
            $html .= '<div class="l'.($level !== '' ? ' '.$level : '').$start.'" id="L'.$n.'"><a href="#L'.$n.'">'.$n.'</a><code>'.($shown === '' ? ' ' : $shown).'</code></div>';
            $before = $level;
        }

        ksort($found);
        $hints = '';
        foreach ($found as $k => [$n, $caught]) {
            $title = str_contains($known[$k][1], '%s') ? sprintf($known[$k][1], $caught !== '' ? mb_substr($caught, 0, 80) : '?') : $known[$k][1];
            $body = str_contains($known[$k][2], '%s') ? sprintf($known[$k][2], $caught !== '' ? mb_substr($caught, 0, 80) : 'the same ones') : $known[$k][2];
            $hints .= '<li><a class="go" href="#L'.$n.'">Line '.$n.'</a><div><b>'.$e($title).'</b><p>'.$e($body).'</p></div></li>';
        }
        if ($hints === '') {
            $hints = $errors === 0
                ? '<li class="ok"><div><b>No errors in this log</b><p>Nothing here looks broken.'.($warnings > 0 ? ' The yellow lines are warnings; most of them are harmless.' : '').'</p></div></li>'
                : '<li class="ok"><div><b>Nothing we recognise at a glance</b><p>Start at the first red block: the first error is usually the cause and the later ones follow from it.</p></div></li>';
        }

        $software = self::software($lines);
        $made = strtotime((string) $row->created_at) ?: time();
        $chips = ($software !== '' ? '<span class="chip"><em>Software</em>'.$e($software).'</span>' : '')
            .'<span class="chip"><em>Lines</em>'.number_format(count($lines)).'</span>'
            .'<span class="chip '.($errors > 0 ? 'bad' : 'good').'"><em>Errors</em>'.number_format($blocks).($blocks !== $errors && $errors > 0 ? ' <small>('.number_format($errors).' lines)</small>' : '').'</span>'
            .'<span class="chip '.($warnings > 0 ? 'warn' : 'good').'"><em>Warnings</em>'.number_format($warnings).'</span>'
            .'<span class="chip"><em>From</em>'.($row->source === 'latest.log' ? 'logs/latest.log' : 'the console, last 100 lines').'</span>';

        $main = '<section class="head"><h1>'.$e($row->name).'</h1>'
            .'<p class="when">Shared <time datetime="'.gmdate('c', $made).'">'.gmdate('j M Y, H:i', $made).' UTC</time> &middot; kept until '.gmdate('j M Y', $made + self::KEEP_DAYS * 86400).' &middot; IP addresses and tokens are hidden</p>'
            .'<div class="chips">'.$chips.'</div></section>'
            .'<section class="hints"><h2>What we noticed</h2><ul>'.$hints.'</ul></section>'
            .'<div class="tools" id="tools">'
            .'<button type="button" data-do="link">Copy link</button>'
            .'<button type="button" data-do="copy">Copy log</button>'
            .'<a href="/log/'.$e($row->id).'/raw">Raw</a>'
            .'<a href="/log/'.$e($row->id).'/raw?dl=1">Download</a>'
            .'<span class="gap"></span>'
            .($errors + $warnings > 0 ? '<label><input type="checkbox" id="only"> Only problems</label>' : '')
            .'<label><input type="checkbox" id="wrap"> Wrap lines</label>'
            .($blocks > 0 ? '<button type="button" data-do="prev" title="Previous error">&uarr;</button><button type="button" data-do="next" title="Next error">&darr; <span id="pos">Errors</span></button>' : '')
            .'</div>'
            .'<div class="log" id="log">'.$html.'</div>';

        return self::shell('Log of '.$row->name, $main, self::script($row->id));
    }

    private static function script(string $id): string
    {
        return <<<JS
<script>
(function () {
  var log = document.getElementById('log'), tools = document.getElementById('tools');
  function say(button, word) { var old = button.textContent; button.textContent = word; setTimeout(function () { button.textContent = old; }, 1400); }
  function put(text, button) {
    if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(text).then(function () { say(button, 'Copied'); }, function () { say(button, 'Could not copy'); }); return; }
    var t = document.createElement('textarea'); t.value = text; document.body.appendChild(t); t.select();
    try { document.execCommand('copy'); say(button, 'Copied'); } catch (e) { say(button, 'Could not copy'); }
    t.remove();
  }
  var starts = Array.prototype.slice.call(log.querySelectorAll('.l.e.s')), at = -1;
  function jump(step) {
    if (!starts.length) return;
    at = (at + step + starts.length) % starts.length;
    var only = document.getElementById('only'); if (only && only.checked) { /* still visible */ }
    starts[at].scrollIntoView({ block: 'center' });
    var old = log.querySelector('.l.here'); if (old) old.classList.remove('here');
    starts[at].classList.add('here');
    var pos = document.getElementById('pos'); if (pos) pos.textContent = (at + 1) + ' of ' + starts.length;
  }
  tools.addEventListener('click', function (ev) {
    var b = ev.target.closest('button'); if (!b) return;
    var what = b.getAttribute('data-do');
    if (what === 'link') put(location.origin + location.pathname, b);
    if (what === 'copy') fetch('/log/$id/raw', { credentials: 'omit' }).then(function (r) { return r.text(); }).then(function (t) { put(t, b); }, function () { say(b, 'Could not copy'); });
    if (what === 'next') jump(1);
    if (what === 'prev') jump(-1);
  });
  var only = document.getElementById('only'), wrap = document.getElementById('wrap');
  if (only) only.addEventListener('change', function () { log.classList.toggle('only', only.checked); });
  wrap.addEventListener('change', function () { log.classList.toggle('wrap', wrap.checked); });
  if (window.innerWidth < 700) { wrap.checked = true; log.classList.add('wrap'); }
  // a line number picked on a phone or from a hint: bring it to the middle
  function target() { var el = location.hash && document.getElementById(location.hash.slice(1)); if (el) { if (only && only.checked && !el.classList.contains('e') && !el.classList.contains('w')) { only.checked = false; log.classList.remove('only'); } el.scrollIntoView({ block: 'center' }); } }
  window.addEventListener('hashchange', target); if (location.hash) setTimeout(target, 50);
})();
</script>
JS;
    }

    /** The page around it: a dark, plain reading page. */
    private static function shell(string $title, string $main, string $script): string
    {
        $e = fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $name = 'Orion';
        try {
            $name = (string) (OrionHostingPages::look()['name'] ?? 'Orion');
        } catch (\Throwable) {
            // the plain name
        }
        $css = <<<'CSS'
:root{--bg:#0e1116;--box:#161a21;--line:#262c36;--ink:#d7dce3;--dim:#8a93a0;--red:#ff8479;--redbg:rgba(255,99,88,.09);--yel:#e3b341;--yelbg:rgba(227,179,65,.08);--grn:#56d38a;--acc:#7cb7ff}
*{box-sizing:border-box}html{scroll-padding-top:120px}
body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
a{color:var(--acc);text-decoration:none}a:hover{text-decoration:underline}
.bar{display:flex;align-items:center;gap:10px;padding:12px 20px;border-bottom:1px solid var(--line)}
.bar .brand{font-weight:800;letter-spacing:.02em;color:var(--ink);font-size:17px}.bar span{color:var(--dim)}
.bar .out{margin-left:auto;font-size:13px}
main{max-width:1500px;margin:0 auto;padding:20px}
.head h1{margin:0 0 4px;font-size:22px;overflow-wrap:anywhere}.when{margin:0 0 14px;color:var(--dim);font-size:13px}
.chips{display:flex;flex-wrap:wrap;gap:8px}
.chip{background:var(--box);border:1px solid var(--line);border-radius:8px;padding:6px 11px;font-size:14px;font-weight:600}
.chip em{font-style:normal;font-weight:400;color:var(--dim);margin-right:7px;font-size:12px;text-transform:uppercase;letter-spacing:.04em}
.chip small{font-weight:400;color:var(--dim)}.chip.bad{color:var(--red);border-color:rgba(255,99,88,.35)}.chip.warn{color:var(--yel);border-color:rgba(227,179,65,.3)}.chip.good{color:var(--grn)}
.hints{margin:18px 0;background:var(--box);border:1px solid var(--line);border-radius:10px;padding:14px 16px}
.hints h2{margin:0 0 8px;font-size:13px;text-transform:uppercase;letter-spacing:.05em;color:var(--dim);font-weight:600}
.hints ul{list-style:none;margin:0;padding:0}.hints li{display:flex;gap:12px;padding:9px 0;border-top:1px solid var(--line)}.hints li:first-child{border-top:0}
.hints .go{flex:none;width:84px;font:13px ui-monospace,Consolas,monospace;padding-top:2px}.hints p{margin:2px 0 0;color:#b3bac5;font-size:14px}.hints li.ok b{color:var(--grn)}
.tools{position:sticky;top:0;z-index:5;display:flex;flex-wrap:wrap;align-items:center;gap:8px;padding:10px 0;background:var(--bg)}
.tools button,.tools a{font:inherit;font-size:13px;color:var(--ink);background:var(--box);border:1px solid var(--line);border-radius:7px;padding:6px 11px;cursor:pointer;text-decoration:none}
.tools button:hover,.tools a:hover{border-color:#3d4654;background:#1c212a}.tools .gap{flex:1}
.tools label{font-size:13px;color:var(--dim);display:flex;align-items:center;gap:5px;cursor:pointer;user-select:none}
.log{background:var(--box);border:1px solid var(--line);border-radius:10px;padding:8px 0;overflow-x:auto;font:13px/1.55 ui-monospace,SFMono-Regular,Consolas,"Liberation Mono",Menlo,monospace}
.l{display:flex;min-width:max-content;border-left:3px solid transparent}.log.wrap .l{min-width:0}
.l a{flex:none;width:62px;padding:0 10px 0 0;text-align:right;color:#55606e;user-select:none;text-decoration:none}.l a:hover{color:var(--acc)}
.l code{font:inherit;white-space:pre;padding-right:16px}.log.wrap .l code{white-space:pre-wrap;overflow-wrap:anywhere}
.l i{font-style:normal;color:#6f7a88}
.l.e{background:var(--redbg);border-left-color:var(--red)}.l.e code{color:#ffb1a9}
.l.w{background:var(--yelbg);border-left-color:var(--yel)}.l.w code{color:#ecd08a}
.l:target,.l.here{background:rgba(124,183,255,.16);border-left-color:var(--acc)}.l:target a,.l.here a{color:var(--acc)}
.log.only .l:not(.e):not(.w){display:none}
.gone{max-width:520px;margin:12vh auto;text-align:center}.gone h1{font-size:24px}.gone p{color:var(--dim)}
footer{max-width:1500px;margin:0 auto;padding:6px 20px 30px;color:var(--dim);font-size:13px}
@media(max-width:640px){main{padding:14px 10px}.l a{width:44px;padding-right:8px}.hints li{flex-direction:column;gap:2px}.bar{padding:10px 12px}.bar .out{display:none}}
CSS;

        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<meta name="robots" content="noindex,nofollow"><meta name="color-scheme" content="dark"><title>'.$e($title).' - '.$e($name).'</title><style>'.$css.'</style></head><body>'
            .'<header class="bar"><a class="brand" href="/home">'.$e(strtolower($name)).'</a><span>/</span><span>shared log</span><a class="out" href="/home">Hosted on '.$e($name).'</a></header>'
            .'<main>'.$main.'</main>'
            .'<footer>Anyone with this link can read this log. It is deleted by itself after '.self::KEEP_DAYS.' days.</footer>'
            .$script.'</body></html>';
    }
}
