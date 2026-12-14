<?php

/*
 * Orion Hosting version 1.9: looking after the servers.
 *
 *   Crash watch    every 2 minutes the panel asks each machine how its servers are. A server on a plan
 *                  that restarted without anyone pressing a button (Stop, Restart, a schedule, a reinstall,
 *                  a version change, sleeping) counts as a crash: the machine itself starts a crashed server
 *                  again. When it crashes twice within a minute the machine leaves it off; then this starts it again, at most
 *                  "crash_restarts" times an hour, then gives up until the member starts it. The owner of
 *                  the server gets a mail (at most one in 6 hours), the site owner a Discord line on giving up.
 *   Daily backups  each night from "backup_hour" (India time, 4 hours long) every server on a plan that
 *                  has backup places gets one backup named "Daily backup DATE", one at a time per machine.
 *                  When all places are taken, the oldest DAILY backup goes; the member's own backups are
 *                  never deleted (no place left = no daily backup, and the Manage box says why).
 *                  A nightly copy job on the machine can send daily backups to outside storage.
 *   Usage graphs   every 10 minutes memory and CPU of every server are written down (kept 3 days);
 *                  Manage shows the last 24 hours. Machines: the 5-minute samples that already exist.
 *   Machines       the owner's page shows each machine's CPU, memory and disk now and over 24 hours;
 *                  Discord line when a disk passes 85% or memory stays above 92%.
 *   Public page    /s/ID: name, online or not, players and version (Minecraft), the address. On by default,
 *                  the owner of a server can switch it off. Only servers on a plan. Not listed by search engines.
 *   Give away      the owner offers a server on a plan to another member; it moves when they accept
 *                  (3 days to answer). Shares end. A free server only goes to someone with no free server of that kind.
 *   Annie          /orion-hosting/bot/servers and /orion-hosting/bot/power with a key: the Discord bot's
 *                  "-servers" command lists the servers of the member whose Discord is connected here.
 *
 * Tables: orion_hosting_prefs (per server switches), orion_hosting_watch (what was seen last),
 *         orion_hosting_usage (the samples), orion_hosting_gifts (offers waiting).
 */

use App\Exceptions\DisplayException;
use App\Models\Backup;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use App\Repositories\Agent\DaemonPowerRepository;
use App\Repositories\Agent\DaemonServerRepository;
use App\Repositories\Agent\DaemonServerStatusRepository;
use App\Services\Backups\DeleteBackupService;
use App\Services\Backups\InitiateBackupService;
use App\Services\Servers\DetailsModificationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class OrionHostingCare
{
    public const PREFS = 'orion_hosting_prefs';
    public const WATCH = 'orion_hosting_watch';
    public const USAGE = 'orion_hosting_usage';
    public const GIFTS = 'orion_hosting_gifts';
    public const DAILY = 'Daily backup';
    public const GIFT_DAYS = 3;

    public static function ready(): void
    {
        if (! Schema::hasTable(self::PREFS)) {
            Schema::create(self::PREFS, function (Blueprint $t): void {
                $t->unsignedInteger('server_id')->primary();
                $t->boolean('auto_restart')->default(true);
                $t->boolean('daily_backup')->default(true);
                $t->boolean('public_page')->default(true);
            });
        }
        if (! Schema::hasTable(self::WATCH)) {
            Schema::create(self::WATCH, function (Blueprint $t): void {
                $t->unsignedInteger('server_id')->primary();
                $t->string('state', 20)->default('');
                $t->unsignedInteger('uptime')->default(0);
                $t->timestamp('seen_at')->nullable();
                $t->boolean('down')->default(false);              // stopped by itself and still off
                $t->timestamp('crash_at')->nullable();
                $t->unsignedInteger('crashes')->default(0);       // since crash_day (a rolling day)
                $t->timestamp('crash_day')->nullable();
                $t->unsignedTinyInteger('restarts')->default(0);  // started again by us since restart_hour
                $t->timestamp('restart_hour')->nullable();
                $t->timestamp('gave_up_at')->nullable();
                $t->timestamp('mailed_at')->nullable();
                $t->timestamp('backup_at')->nullable();
                $t->string('backup_note', 200)->default('');
            });
        }
        if (! Schema::hasTable(self::USAGE)) {
            Schema::create(self::USAGE, function (Blueprint $t): void {
                $t->bigIncrements('id');
                $t->unsignedInteger('server_id');
                $t->timestamp('at')->nullable();
                $t->unsignedSmallInteger('cpu')->default(0);
                $t->unsignedInteger('memory')->default(0);
                $t->index(['server_id', 'at']);
            });
        }
        if (! Schema::hasTable(self::GIFTS)) {
            Schema::create(self::GIFTS, function (Blueprint $t): void {
                $t->increments('id');
                $t->unsignedInteger('server_id')->unique();
                $t->unsignedInteger('from_user');
                $t->unsignedInteger('to_user')->index();
                $t->timestamp('created_at')->nullable();
            });
        }
    }

    /** The switches of one server (missing row = all on). */
    public static function prefs(int $serverId): object
    {
        $row = DB::table(self::PREFS)->where('server_id', $serverId)->first();

        return (object) [
            'auto_restart' => $row === null || (bool) $row->auto_restart,
            'daily_backup' => $row === null || (bool) $row->daily_backup,
            'public_page' => $row === null || (bool) $row->public_page,
        ];
    }

    /** Somebody asked for a stop or restart of this server (our buttons, Annie, sleeping): not a crash. */
    public static function mark(int $serverId): void
    {
        Cache::put('orion-hosting:asked:'.$serverId, time(), 900);
    }

    /** Did anyone ask for this server to stop or restart since then? */
    public static function asked(Server $server, Carbon $since): bool
    {
        if ((int) Cache::get('orion-hosting:asked:'.$server->id, 0) >= $since->timestamp) {
            return true;
        }
        $events = DB::table('activity_logs as a')->join('activity_log_subjects as s', 's.activity_log_id', '=', 'a.id')
            ->where('s.subject_type', 'server')->where('s.subject_id', $server->id)->where('a.timestamp', '>=', $since)
            ->where(fn ($q) => $q->where('a.event', 'like', 'server:power.%')->orWhere('a.event', 'like', 'server:%install%')
                ->orWhere('a.event', 'like', 'server:backup.restore%')->orWhere('a.event', 'like', 'server:breefer.%')
                ->orWhere('a.event', 'like', 'server:startup.%')->orWhere('a.event', 'like', 'server:settings.%'))
            ->exists();
        if ($events) {
            return true;
        }

        // a schedule of the server that stops, restarts or sends a command ran in that time
        return DB::table('schedules as s')->join('tasks as t', 't.schedule_id', '=', 's.id')
            ->where('s.server_id', $server->id)->whereIn('t.action', ['power', 'command'])
            ->where('s.last_run_at', '>=', $since->copy()->subMinutes(2))->exists();
    }

    private static function restartLimit(): int
    {
        return max(1, min(10, (int) OrionHosting::setting('crash_restarts')));
    }

    // ------------------------------------------------------------------ every 2 minutes

    public static function watch(): void
    {
        OrionHosting::ready();
        $now = now();
        $sampleNow = ((int) $now->format('i')) % 10 < 2;
        $rows = DB::table(OrionHosting::SERVERS)->get()->keyBy('server_id');
        $asleep = array_map('intval', DB::table(OrionHostingSleep::TABLE)->whereNotNull('asleep_at')->pluck('server_id')->all());
        $usage = [];
        $diskBytes = [];      // how much each server's files take now (for the daily-backup size limit)
        foreach (Node::query()->get() as $node) {
            try {
                $list = app(DaemonServerStatusRepository::class)->setNode($node)->getAllServerStatus();
            } catch (\Throwable $e) {
                continue;      // the machine is not answering: the five-minute check tells the owner
            }
            $byUuid = [];
            foreach ($list as $one) {
                $uuid = (string) ($one['configuration']['uuid'] ?? $one['uuid'] ?? '');
                if ($uuid !== '') {
                    $byUuid[$uuid] = $one;
                }
            }
            foreach (Server::query()->where('node_id', $node->id)->get() as $server) {
                $one = $byUuid[(string) $server->uuid] ?? null;
                if ($one === null) {
                    continue;
                }
                $state = (string) ($one['state'] ?? 'unknown');
                $use = (array) ($one['utilization'] ?? []);
                $diskBytes[(int) $server->id] = (float) ($use['disk_bytes'] ?? 0);
                if ($sampleNow) {
                    $usage[] = [
                        'server_id' => $server->id, 'at' => $now,
                        'cpu' => (int) min(65000, round((float) ($use['cpu_absolute'] ?? 0))),
                        'memory' => (int) round(((float) ($use['memory_bytes'] ?? 0)) / 1048576),
                    ];
                }
                $row = $rows[$server->id] ?? null;
                if ($row !== null) {
                    try {
                        self::look($server, $row, $state, (int) round(((float) ($use['uptime'] ?? 0)) / 1000), in_array((int) $server->id, $asleep, true));
                    } catch (\Throwable $e) {
                        Log::warning('orion-hosting: crash watch failed for "'.$server->name.'": '.$e->getMessage());
                    }
                }
            }
            try {
                self::nightly($node, $rows, $diskBytes);
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: daily backup failed on "'.$node->name.'": '.$e->getMessage());
            }
        }
        if ($usage !== []) {
            DB::table(self::USAGE)->insert($usage);
        }
        if ($sampleNow && (int) $now->format('i') < 2) {
            try {
                self::nudgeUpgrades();      // version 2.10, once an hour
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: upgrade check failed: '.$e->getMessage());
            }
        }
        if ($sampleNow && (int) $now->format('G') === 4 && (int) $now->format('i') < 2) {
            DB::table(self::USAGE)->where('at', '<', $now->copy()->subDays(3))->delete();
            DB::table(self::GIFTS)->where('created_at', '<', $now->copy()->subDays(self::GIFT_DAYS))->delete();
        }
    }

    /** Hours a server has to be maxed out before its owner hears about it, and how often at most. */
    public const NUDGE_HOURS = 3;
    public const NUDGE_DAYS = 7;

    /**
     * Version 2.10 (2026-12-09, the owner asked): a server on a plan that used all of its CPU or
     * memory for hours gets one friendly mail and DM to its owner suggesting a bigger plan, at most
     * once a week per server. Usage is sampled every 10 minutes; "all" means 95% of its limit in at
     * least 80% of the samples of the last NUDGE_HOURS hours. Sleeping or suspended servers are skipped.
     */
    private static function nudgeUpgrades(): void
    {
        $since = now()->subHours(self::NUDGE_HOURS);
        $least = self::NUDGE_HOURS * 6 - 2;      // about one sample every 10 minutes: skip servers that were off part of the time
        $samples = DB::table(self::USAGE)->where('at', '>=', $since)->get()->groupBy('server_id');
        foreach (DB::table(OrionHosting::SERVERS)->whereNull('suspended_at')->get() as $row) {
            $list = $samples[$row->server_id] ?? collect();
            if ($list->count() < $least) {
                continue;
            }
            $server = Server::query()->find($row->server_id);
            if ($server === null || $server->isSuspended()) {
                continue;
            }
            $cpuFull = (int) $server->cpu > 0 ? $list->filter(fn ($s) => (int) $s->cpu >= (int) $server->cpu * 0.95)->count() : 0;
            $memFull = (int) $server->memory > 0 ? $list->filter(fn ($s) => (int) $s->memory >= (int) $server->memory * 0.95)->count() : 0;
            $need = (int) ceil($list->count() * 0.8);
            $what = $cpuFull >= $need && $memFull >= $need ? 'processor and memory' : ($cpuFull >= $need ? 'processor (CPU)' : ($memFull >= $need ? 'memory' : ''));
            if ($what === '' || ! Cache::add('orion-hosting:upgrade-nudge:'.$server->id, 1, now()->addDays(self::NUDGE_DAYS))) {
                continue;
            }
            $owner = User::query()->find($server->owner_id);
            if ($owner === null || str_ends_with(strtolower((string) ($owner->email ?? '')), '.invalid')) {
                continue;
            }
            OrionHostingWatch::alert($owner, '"'.$server->name.'" could use more power', [
                'Your server **'.$server->name.'** has been using all of its '.$what.' for the last '.self::NUDGE_HOURS.' hours.',
                'That is when lag and freezes start. A bigger plan gives it more room, and the world and files stay as they are.',
                'You can upgrade any time on My servers. Nothing to do if it runs fine for you.',
            ], 'See bigger plans', url('/my-servers'));
            Log::info('orion-hosting: told the owner of "'.$server->name.'" it is short of '.$what.'.');
        }
    }

    /** One server on a plan: did it crash, does it need starting again. */
    private static function look(Server $server, object $row, string $state, int $uptime, bool $asleep): void
    {
        $now = now();
        $w = DB::table(self::WATCH)->where('server_id', $server->id)->first();
        $save = ['state' => $state, 'uptime' => $uptime, 'seen_at' => $now];
        if ($w === null || $w->seen_at === null) {
            DB::table(self::WATCH)->updateOrInsert(['server_id' => $server->id], $save);

            return;
        }
        $since = Carbon::parse($w->seen_at);
        $gap = max(0, $now->timestamp - $since->timestamp);
        $busy = $server->isSuspended() || $server->status !== null || $asleep || (int) $row->stage === 2;
        $was = (string) $w->state;
        $prefs = self::prefs((int) $server->id);
        $on = OrionHosting::on('crash_on');
        $owner = User::query()->find($server->owner_id);
        $canMail = $owner !== null && ($w->mailed_at === null || Carbon::parse($w->mailed_at)->lt($now->copy()->subHours(6)));

        // running before, and now running with less uptime than it had then plus the time since (it started over), or
        // caught while starting up. Without a restart the uptime grows by the time since the last look, give or take a
        // few seconds.
        $restartedAlone = $was === 'running' && (($state === 'running' && $uptime > 0 && $uptime + 10 < (int) $w->uptime + $gap && $gap < 1800) || $state === 'starting');
        // stopped and left off: only a crash when it crashed shortly before (the machine starts a crashed server
        // again by itself, and leaves it off when it crashes twice within a minute). A plain stop, also one typed
        // in the console, looks the same from here and is left alone.
        $stoppedAlone = in_array($was, ['running', 'starting'], true) && $state === 'offline'
            && $w->crash_at !== null && Carbon::parse($w->crash_at)->gt($now->copy()->subMinutes(5));
        $crashed = ! $busy && ($restartedAlone || $stoppedAlone) && ! self::asked($server, $since->copy()->subSeconds(30));
        if ($crashed) {
            $fresh = $w->crash_day === null || Carbon::parse($w->crash_day)->lt($now->copy()->subDay());
            $save['crash_day'] = $fresh ? $now : $w->crash_day;
            $save['crashes'] = $fresh ? 1 : (int) $w->crashes + 1;
            $save['crash_at'] = $now;
            if ($stoppedAlone) {
                $save['down'] = true;
            }
            Log::info('orion-hosting: "'.$server->name.'" '.($stoppedAlone ? 'stopped' : 'restarted').' without anyone asking (crash).');
            if ($restartedAlone && $on && $save['crashes'] >= 3 && $canMail) {
                $save['mailed_at'] = $now;
                $canMail = false;
                OrionHostingWatch::alert($owner, '"'.$server->name.'" keeps restarting', [
                    'Your server **'.$server->name.'** stopped by itself **'.$save['crashes'].' times** in the last day. Each time it was started again automatically.',
                    'This usually means something on it is broken: a plugin or mod, too little memory, or a bad setting. The last lines in the console show the reason.',
                    'Open it in the panel and look at the console, or ask us in Discord.',
                ], 'Open My servers', url('/my-servers'));
            }
        }

        $down = (bool) ($save['down'] ?? $w->down);
        if ($down && ! $crashed && $w->crash_at !== null && self::asked($server, Carbon::parse($w->crash_at))) {
            // the member pressed Start or Stop after the crash: their call now
            $down = false;
            $save['down'] = false;
            $save['gave_up_at'] = null;
        }
        if ($down && $state === 'offline' && ! $busy && $on && $prefs->auto_restart && ($w->gave_up_at === null || isset($save['gave_up_at']))) {
            $hour = $w->restart_hour !== null && Carbon::parse($w->restart_hour)->gt($now->copy()->subHour()) ? Carbon::parse($w->restart_hour) : null;
            $count = $hour !== null ? (int) $w->restarts : 0;
            if ($count < self::restartLimit()) {
                app(DaemonPowerRepository::class)->setServer($server)->send('start');
                $save['restarts'] = $count + 1;
                $save['restart_hour'] = $hour ?? $now;
                Log::info('orion-hosting: started "'.$server->name.'" again after it stopped by itself ('.($count + 1).' this hour).');
                if ($count === 0 && $canMail) {
                    $save['mailed_at'] = $now;
                    OrionHostingWatch::alert($owner, '"'.$server->name.'" stopped by itself', [
                        'Your server **'.$server->name.'** crashed twice in a row and was left off, so we started it again.',
                        'Nothing to do if it runs now. If it happens again, the last lines in the console show the reason.',
                        'Do not want this? Open Manage on My servers and switch "Start again after a crash" off.',
                    ], 'Open My servers', url('/my-servers'));
                }
            } else {
                $save['gave_up_at'] = $now;
                if ($owner !== null) {
                    $save['mailed_at'] = $now;
                    OrionHostingWatch::alert($owner, '"'.$server->name.'" keeps crashing', [
                        'Your server **'.$server->name.'** stopped by itself '.self::restartLimit().' times within an hour, so we stopped starting it again.',
                        'Something on it is broken: a plugin or mod, too little memory, or a bad setting. Open it in the panel and look at the last lines in the console.',
                        'Once it is fixed, press Start. Ask us in Discord if you are stuck.',
                    ], 'Open My servers', url('/my-servers'));
                }
                if (! str_ends_with(strtolower((string) ($owner->email ?? '')), '.invalid')) OrionHosting::tellOwner('**"'.$server->name.'"** ('.($owner->username ?? 'someone').', '.$row->plan_name.') crashed '.self::restartLimit().' times in an hour. It is left off; the owner of the server got a mail.');
            }
        } elseif ($down && $state === 'offline' && ! $busy && $on && ! $prefs->auto_restart && $crashed && $canMail) {
            $save['mailed_at'] = $now;
            OrionHostingWatch::alert($owner, '"'.$server->name.'" stopped by itself', [
                'Your server **'.$server->name.'** crashed twice in a row and is off now.',
                'Starting it again by itself is switched off for this server. Press Start on My servers or in the panel.',
            ], 'Open My servers', url('/my-servers'));
        }
        if ($state === 'running' && $uptime >= 300) {
            $save['down'] = false;
            $save['gave_up_at'] = null;
        }
        DB::table(self::WATCH)->where('server_id', $server->id)->update($save);
    }

    // ------------------------------------------------------------------ daily backups

    /**
     * Servers whose files are bigger than this get no daily backup: backups are copied to a small
     * free storage bucket (20 GB in all, shared with other copies), and one big world would fill it.
     */
    public const DAILY_MAX_GB = 8;

    /** One daily backup at a time on each machine, in the night window. */
    private static function nightly(Node $node, $rows, array $diskBytes = []): void
    {
        if (! OrionHosting::on('backup_on') || $rows->isEmpty()) {
            return;
        }
        $from = max(0, min(23, (int) OrionHosting::setting('backup_hour')));
        $hour = (int) now()->format('G');
        if ((($hour - $from + 24) % 24) >= 4) {
            return;
        }
        $running = DB::table('backups')->join('servers', 'servers.id', '=', 'backups.server_id')
            ->where('servers.node_id', $node->id)->whereNull('backups.completed_at')->whereNull('backups.deleted_at')
            ->where('backups.created_at', '>', now()->subHours(3))->exists();
        if ($running) {
            return;
        }
        $done = DB::table(self::WATCH)->whereNotNull('backup_at')->where('backup_at', '>', now()->subHours(20))->pluck('server_id')->all();
        $servers = Server::query()->where('node_id', $node->id)->whereIn('id', $rows->keys()->all())->whereNotIn('id', $done)->orderBy('id')->get();
        foreach ($servers as $server) {
            $row = $rows[$server->id];
            if ($server->isSuspended() || $server->status !== null || (int) $row->stage === 2) {
                continue;
            }
            $note = function (string $text) use ($server): void {
                DB::table(self::WATCH)->updateOrInsert(['server_id' => $server->id], ['backup_at' => now(), 'backup_note' => mb_substr($text, 0, 200)]);
            };
            if (! self::prefs((int) $server->id)->daily_backup) {
                $note('Daily backups are switched off for this server.');

                continue;
            }
            // the member's own storage (OrionHostingStore.php): any size, any plan; the helper on the machine sends it
            if (OrionHostingStore::usesOwn((int) $server->id)) {
                $note(OrionHostingStore::queue($server, 'daily'));

                continue;
            }
            $limit = (int) $server->backup_limit;
            if ($limit <= 0) {
                $note('This plan has no backup places, so there is no daily backup.');

                continue;
            }
            $size = (float) ($diskBytes[(int) $server->id] ?? 0) / 1073741824;
            if ($size > self::DAILY_MAX_GB) {
                $note('No daily backup here: your files take '.number_format($size, 1).' GB, and daily backups to our storage are for servers up to '.self::DAILY_MAX_GB.' GB. Connect your own storage below and they go there, any size.');

                continue;
            }
            $have = Backup::query()->where('server_id', $server->id)
                ->where(fn ($q) => $q->whereNull('completed_at')->orWhere('is_successful', true))->orderBy('created_at')->get();
            if ($have->count() >= $limit) {
                $old = $have->first(fn ($b) => ! $b->is_locked && $b->completed_at !== null && str_starts_with((string) $b->name, self::DAILY));
                if ($old === null) {
                    $note('Not made on '.now()->format('j M').': all '.$limit.' backup places hold your own backups. Delete one in the panel to make room.');

                    continue;
                }
                app(DeleteBackupService::class)->handle($old);
            }
            app(InitiateBackupService::class)->handle($server, self::DAILY.' '.now()->format('Y-m-d'), false, null, true);
            $note('Made on '.now()->format('j M, H:i').'.');
            Log::info('orion-hosting: daily backup started for "'.$server->name.'".');

            return;      // the next one in two minutes, once this one is done
        }
    }

    // ------------------------------------------------------------------ machines

    /** From the five-minute check: Discord line when a disk is nearly full or memory stays high. */
    public static function machineWarn(Node $node, array $live): void
    {
        if (! $live['ok'] || ! OrionHosting::on('machine_warn')) {
            return;
        }
        if ($live['disk'] >= 85 && ! Cache::has('orion-hosting:warn-disk:'.$node->id)) {
            Cache::put('orion-hosting:warn-disk:'.$node->id, 1, 86400);
            OrionHosting::tellOwner('**Machine "'.$node->name.'": the disk is '.$live['disk'].'% full.** Delete old backups or files, or add disk space, before it fills up (a full disk stops every server on it).');
        }
        if ($live['memory'] >= 92) {
            $before = (int) Cache::get('orion-hosting:mem-high:'.$node->id, 0);
            Cache::put('orion-hosting:mem-high:'.$node->id, $before + 1, 900);
            if ($before >= 1 && ! Cache::has('orion-hosting:warn-mem:'.$node->id)) {
                Cache::put('orion-hosting:warn-mem:'.$node->id, 1, 6 * 3600);
                OrionHosting::tellOwner('**Machine "'.$node->name.'": memory is '.$live['memory'].'% used** for over 5 minutes. Servers may get stopped by the system when it runs out.');
            }
        } else {
            Cache::forget('orion-hosting:mem-high:'.$node->id);
        }
    }

    /** For the owner's page: CPU, memory and disk now and a 24-hour line of each machine. */
    public static function machineGraph(Node $node): string
    {
        $live = OrionHosting::live($node);
        $points = DB::table(OrionHosting::SAMPLES)->where('node_id', $node->id)->where('at', '>=', now()->subDay())->orderBy('at')
            ->get(['at', 'ok', 'cpu', 'memory', 'disk']);
        $line = function (string $field, string $colour) use ($points): string {
            $n = count($points);
            if ($n < 2) {
                return '';
            }
            $start = now()->subDay()->timestamp;
            $xy = [];
            foreach ($points as $p) {
                $x = round((Carbon::parse($p->at)->timestamp - $start) / 86400 * 600, 1);
                $y = round(80 - min(100, (int) $p->$field) * 0.78, 1);
                $xy[] = $x.','.$y;
            }

            return '<polyline fill="none" stroke="'.$colour.'" stroke-width="1.6" points="'.implode(' ', $xy).'"/>';
        };
        $meter = fn (string $label, int $pct, string $cls) => '<div class="mm"><span>'.$label.'</span><div class="bar '.$cls.'"><i style="width:'.max(0, min(100, $pct)).'%"></i></div><b>'.$pct.'%</b></div>';
        $tone = fn (int $pct, int $warn) => $pct >= $warn ? 'hot' : '';

        return '<div class="usage">'
            .($live['ok']
                ? $meter('CPU', $live['cpu'], $tone($live['cpu'], 90)).$meter('Memory', $live['memory'], $tone($live['memory'], 92)).$meter('Disk', $live['disk'], $tone($live['disk'], 85))
                : '<p class="small">No numbers: the machine is not answering.</p>')
            .'<svg class="spark" viewBox="0 0 600 82" preserveAspectRatio="none" role="img" aria-label="CPU and memory over the last 24 hours">'
            .'<line x1="0" y1="2" x2="600" y2="2" class="grid"/><line x1="0" y1="41" x2="600" y2="41" class="grid"/><line x1="0" y1="80" x2="600" y2="80" class="grid"/>'
            .$line('memory', '#a78bfa').$line('cpu', '#4fd6e0').$line('disk', '#f5c542').'</svg>'
            .'<p class="small key"><i style="background:#4fd6e0"></i>CPU <i style="background:#a78bfa"></i>Memory <i style="background:#f5c542"></i>Disk &middot; last 24 hours'
            .($live['ok'] ? ' &middot; '.$live['running'].' of '.$live['servers'].' servers running' : '').'</p></div>';
    }

    // ------------------------------------------------------------------ the member's Manage box

    /** GET /servers/{id}/care: switches, crashes, backups, public page, offer, and the 24-hour usage. */
    public static function info(Request $request, string $identifier): JsonResponse
    {
        self::ready();
        [$server, $role] = OrionHostingShare::reach($request, $identifier);
        $row = DB::table(OrionHosting::SERVERS)->where('server_id', $server->id)->first();
        $w = DB::table(self::WATCH)->where('server_id', $server->id)->first();
        $prefs = self::prefs((int) $server->id);
        $points = DB::table(self::USAGE)->where('server_id', $server->id)->where('at', '>=', now()->subDay())->orderBy('at')
            ->get(['at', 'cpu', 'memory'])->map(fn ($p) => [Carbon::parse($p->at)->timestamp, (int) $p->cpu, (int) $p->memory])->all();
        $out = [
            'role' => $role,
            'on_plan' => $row !== null,
            'usage' => ['now' => time(), 'points' => $points, 'memory_max' => (int) $server->memory, 'cpu_max' => (int) $server->cpu],
        ];
        if ($role !== 'owner' || $row === null) {
            return new JsonResponse($out);
        }
        $crashLine = '';
        if ($w !== null && $w->crash_at !== null && Carbon::parse($w->crash_at)->gt(now()->subDay())) {
            $crashLine = 'Stopped by itself '.((int) $w->crashes === 1 ? 'once' : (int) $w->crashes.' times').' in the last day, last at '.Carbon::parse($w->crash_at)->format('j M, H:i').'.'
                .($w->gave_up_at !== null ? ' It kept crashing, so it is left off: fix it, then press Start.' : '');
        }
        $gift = DB::table(self::GIFTS)->where('server_id', $server->id)->where('created_at', '>', now()->subDays(self::GIFT_DAYS))->first();
        $out += [
            'auto_restart' => $prefs->auto_restart,
            'daily_backup' => $prefs->daily_backup,
            'public_page' => $prefs->public_page,
            'crash_on' => OrionHosting::on('crash_on'),
            'backup_on' => OrionHosting::on('backup_on'),
            'public_on' => OrionHosting::on('public_on'),
            'gift_on' => OrionHosting::on('gift_on'),
            'crash_line' => $crashLine,
            'backup_line' => OrionHostingStore::usesOwn((int) $server->id)
                ? ((string) ($w->backup_note ?? '') !== '' ? (string) $w->backup_note : 'It goes to your own storage, the first one tonight.')
                : ((int) $server->backup_limit <= 0 ? 'This plan has no backup places. Connect your own storage below to get daily backups there.' : ((string) ($w->backup_note ?? '') !== '' ? (string) $w->backup_note : 'The first one is made tonight.')),
            'backup_places' => OrionHostingStore::usesOwn((int) $server->id) ? 0 : (int) $server->backup_limit,
            'public_link' => url('/s/'.$server->uuidShort),
            'store' => OrionHostingStore::summary($server),
            'paid' => (float) $row->price > 0,
            'gift' => $gift ? ['to' => (string) User::query()->whereKey($gift->to_user)->value('username'), 'until' => Carbon::parse($gift->created_at)->addDays(self::GIFT_DAYS)->format('j M, H:i')] : null,
        ];

        return new JsonResponse($out);
    }

    /** POST /servers/{id}/care {auto_restart|daily_backup|public_page: 0/1}: the owner flips a switch. */
    public static function set(Request $request, string $identifier): JsonResponse
    {
        self::ready();
        [$server] = OrionHostingShare::reach($request, $identifier, true);
        if (! DB::table(OrionHosting::SERVERS)->where('server_id', $server->id)->exists()) {
            throw new DisplayException('That is only for servers on a plan.');
        }
        $values = [];
        foreach (['auto_restart', 'daily_backup', 'public_page'] as $key) {
            if ($request->has($key)) {
                $values[$key] = $request->boolean($key);
            }
        }
        if ($values === []) {
            throw new DisplayException('Nothing to change.');
        }
        $now = self::prefs((int) $server->id);
        DB::table(self::PREFS)->updateOrInsert(['server_id' => $server->id], $values + (array) $now);

        return new JsonResponse(['ok' => true] + $values);
    }

    // ------------------------------------------------------------------ the public page

    /** What /s/ID shows, or null when there is no such page. */
    public static function publicInfo(string $identifier): ?array
    {
        if (! OrionHosting::on('public_on') || ! preg_match('/^[a-z0-9]{8}$/', $identifier)) {
            return null;
        }
        self::ready();
        $server = Server::query()->with(['allocation', 'node'])->where('uuidShort', $identifier)->first();
        $row = $server ? DB::table(OrionHosting::SERVERS)->where('server_id', $server->id)->first() : null;
        if ($server === null || $row === null || ! self::prefs((int) $server->id)->public_page) {
            return null;
        }
        $minecraft = array_key_exists((int) $server->egg_id, OrionHosting::types('minecraft'));
        $alloc = $server->allocation;
        $host = $alloc ? ($alloc->ip_alias ?: ($alloc->ip !== '0.0.0.0' ? $alloc->ip : ($server->node->fqdn ?? ''))) : '';
        $state = $server->isSuspended() ? 'suspended' : 'unknown';
        if ($state === 'unknown') {
            $state = Cache::remember('orion-hosting:pubstate:'.$server->id, 60, function () use ($server) {
                try {
                    return (string) (app(DaemonServerRepository::class)->setServer($server)->getDetails()['state'] ?? 'unknown');
                } catch (\Throwable) {
                    return 'unknown';
                }
            });
            if ($state === 'offline' && DB::table(OrionHostingSleep::TABLE)->where('server_id', $server->id)->whereNotNull('asleep_at')->exists()) {
                $state = 'asleep';
            }
        }
        $ping = null;
        if ($minecraft && $alloc && $host !== '' && in_array($state, ['running', 'asleep'], true)) {
            $ping = Cache::remember('orion-hosting:ping:'.$server->id, 60, fn () => self::ping($host, (int) $alloc->port) ?? false) ?: null;
        }

        return [
            'name' => (string) $server->name,
            'minecraft' => $minecraft,
            'state' => $state,
            'address' => $alloc && $host !== '' ? $host.((int) $alloc->port !== 25565 || ! $minecraft ? ':'.(int) $alloc->port : '') : '',
            'players' => $ping ? $ping['online'] : null,
            'max' => $ping ? $ping['max'] : null,
            'version' => $ping ? $ping['version'] : '',
            'motd' => $ping ? $ping['motd'] : '',
            'plan' => (string) $row->plan_name,
        ];
    }

    /** Asks a Minecraft (Java) server how many are on: the same question the game's server list asks. */
    public static function ping(string $host, int $port): ?array
    {
        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return null;
        }
        $socket = @fsockopen($ip, $port, $errno, $errstr, 2);
        if ($socket === false) {
            return null;
        }
        try {
            stream_set_timeout($socket, 2);
            $varint = function (int $value): string {
                $out = '';
                do {
                    $byte = $value & 0x7F;
                    $value >>= 7;
                    if ($value !== 0) {
                        $byte |= 0x80;
                    }
                    $out .= chr($byte);
                } while ($value !== 0);

                return $out;
            };
            $hello = $varint(0).$varint(767).$varint(strlen($host)).$host.pack('n', $port).$varint(1);
            fwrite($socket, $varint(strlen($hello)).$hello.$varint(1).chr(0));
            $read = function () use ($socket): int {
                $value = 0;
                for ($i = 0; $i < 5; $i++) {
                    $c = fread($socket, 1);
                    if ($c === '' || $c === false) {
                        throw new \RuntimeException('closed');
                    }
                    $value |= (ord($c) & 0x7F) << (7 * $i);
                    if ((ord($c) & 0x80) === 0) {
                        return $value;
                    }
                }

                return $value;
            };
            $read();
            $read();
            $length = min(65536, $read());
            $json = '';
            while (strlen($json) < $length) {
                $chunk = fread($socket, $length - strlen($json));
                if ($chunk === '' || $chunk === false) {
                    break;
                }
                $json .= $chunk;
            }
            $data = json_decode($json, true);
            if (! is_array($data)) {
                return null;
            }
            $text = function ($part) use (&$text): string {
                if (is_string($part)) {
                    return $part;
                }
                if (! is_array($part)) {
                    return '';
                }
                $s = (string) ($part['text'] ?? '');
                foreach ((array) ($part['extra'] ?? []) as $more) {
                    $s .= $text($more);
                }

                return $s;
            };
            $motd = trim(preg_replace('/\x{00A7}./u', '', $text($data['description'] ?? '')) ?? '');

            return [
                'online' => (int) ($data['players']['online'] ?? 0),
                'max' => (int) ($data['players']['max'] ?? 0),
                'version' => mb_substr(preg_replace('/\x{00A7}./u', '', (string) ($data['version']['name'] ?? '')) ?? '', 0, 40),
                'motd' => mb_substr($motd, 0, 160),
            ];
        } catch (\Throwable) {
            return null;
        } finally {
            fclose($socket);
        }
    }

    // ------------------------------------------------------------------ giving a server away

    /** POST /servers/{id}/give {who}: the owner offers it. */
    public static function give(Request $request, string $identifier): JsonResponse
    {
        self::ready();
        if (! OrionHosting::on('gift_on')) {
            throw new DisplayException('Giving servers away is switched off.');
        }
        [$server] = OrionHostingShare::reach($request, $identifier, true);
        $owner = $request->user();
        OrionHosting::limit($owner);
        $row = DB::table(OrionHosting::SERVERS)->where('server_id', $server->id)->first();
        if ($row === null) {
            throw new DisplayException('Only servers on a plan can be given away.');
        }
        $who = trim((string) $request->input('who'));
        $to = $who === '' ? null : User::query()->where('username', $who)->orWhere('email', $who)->first();
        if ($to === null) {
            throw new DisplayException('No member with that username or email. They need an account here first.');
        }
        if ((int) $to->id === (int) $owner->id) {
            throw new DisplayException('That is you.');
        }
        self::canTake($server, $row, $to);
        DB::table(self::GIFTS)->where('server_id', $server->id)->delete();
        DB::table(self::GIFTS)->insert(['server_id' => $server->id, 'from_user' => $owner->id, 'to_user' => $to->id, 'created_at' => now()]);
        OrionHosting::mail($to, $owner->username.' wants to give you a server', [
            '**'.$owner->username.'** wants to give you the server **'.$server->name.'** ('.$row->plan_name.' plan).',
            'Open "My servers" to accept or decline. The offer ends in '.self::GIFT_DAYS.' days.',
            'If you accept, it becomes yours: you renew it from then on.',
        ], 'Open My servers', url('/my-servers'));

        return new JsonResponse(['ok' => true, 'username' => $to->username]);
    }

    /** Can this member take this server? Throws the reason when not. */
    private static function canTake(Server $server, object $row, User $to): void
    {
        if (DB::table(OrionHosting::ORDERS)->where('target_server_id', $server->id)->where('status', 'pending')->exists()) {
            throw new DisplayException('An order for this server is waiting. Wait until it is approved or cancel it first.');
        }
        if ((int) $row->stage === 2) {
            throw new DisplayException('A suspended server cannot be given away. Renew it first.');
        }
        if ((float) $row->price <= 0) {
            $plan = OrionHosting::plan((int) $row->plan_id);
            $kind = $plan->kind ?? 'minecraft';
            $hasFree = DB::table(OrionHosting::SERVERS.' as s')->join(OrionHosting::PLANS.' as p', 'p.id', '=', 's.plan_id')
                ->where('s.user_id', $to->id)->where('s.price', '<=', 0)->where('p.kind', $kind)->exists();
            if ($hasFree) {
                throw new DisplayException($to->username.' already has a free server of this kind. One free server each.');
            }
        }
    }

    /** POST /servers/{id}/give/cancel */
    public static function giveCancel(Request $request, string $identifier): JsonResponse
    {
        self::ready();
        [$server] = OrionHostingShare::reach($request, $identifier, true);
        DB::table(self::GIFTS)->where('server_id', $server->id)->delete();

        return new JsonResponse(['ok' => true]);
    }

    /** For My servers: servers offered to this member. */
    public static function offers(User $user): array
    {
        $out = [];
        foreach (DB::table(self::GIFTS)->where('to_user', $user->id)->where('created_at', '>', now()->subDays(self::GIFT_DAYS))->get() as $g) {
            $server = Server::query()->find($g->server_id);
            $row = $server ? DB::table(OrionHosting::SERVERS)->where('server_id', $server->id)->first() : null;
            if ($server === null || $row === null || (int) $server->owner_id !== (int) $g->from_user) {
                continue;
            }
            $until = $row->paid_until ? Carbon::parse($row->paid_until) : null;
            $out[] = [
                'id' => (int) $g->id,
                'name' => $server->name,
                'from' => (string) User::query()->whereKey($g->from_user)->value('username'),
                'plan' => $row->plan_name,
                'free' => (float) $row->price <= 0,
                'price' => OrionHosting::money((float) $row->price, (string) $row->currency),
                'until' => $until ? $until->format('j M Y') : '',
                'ends' => Carbon::parse($g->created_at)->addDays(self::GIFT_DAYS)->format('j M, H:i'),
            ];
        }

        return $out;
    }

    /** POST /gifts/{id}/accept or /decline */
    public static function answer(Request $request, int $id, bool $yes): JsonResponse
    {
        self::ready();
        $me = $request->user();
        $g = DB::table(self::GIFTS)->where('id', $id)->where('to_user', $me->id)->where('created_at', '>', now()->subDays(self::GIFT_DAYS))->first();
        if ($g === null) {
            throw new DisplayException('That offer is gone.');
        }
        $server = Server::query()->find($g->server_id);
        $row = $server ? DB::table(OrionHosting::SERVERS)->where('server_id', $server->id)->first() : null;
        $from = User::query()->find($g->from_user);
        if ($server === null || $row === null || $from === null || (int) $server->owner_id !== (int) $g->from_user) {
            DB::table(self::GIFTS)->where('id', $id)->delete();
            throw new DisplayException('That offer is gone.');
        }
        if (! $yes) {
            DB::table(self::GIFTS)->where('id', $id)->delete();
            OrionHosting::mail($from, $me->username.' declined "'.$server->name.'"', [
                '**'.$me->username.'** did not take the server **'.$server->name.'**. It stays yours.',
            ], 'Open My servers', url('/my-servers'));

            return new JsonResponse(['ok' => true, 'taken' => false]);
        }
        self::canTake($server, $row, $me);
        OrionHosting::oneAtATime(function () use ($server, $me, $id): void {
            app(DetailsModificationService::class)->handle($server, [
                'owner_id' => $me->id, 'name' => $server->name, 'external_id' => $server->external_id, 'description' => $server->description,
            ]);
            DB::table(OrionHosting::SERVERS)->where('server_id', $server->id)->update(['user_id' => $me->id, 'updated_at' => now()]);
            DB::table('subusers')->where('server_id', $server->id)->where('user_id', $me->id)->delete();
            OrionHostingShare::forget((int) $server->id);
            DB::table(self::GIFTS)->where('id', $id)->delete();
        });
        OrionHosting::mail($from, $me->username.' took "'.$server->name.'"', [
            '**'.$me->username.'** accepted the server **'.$server->name.'**. It is theirs now: it is gone from your list and you can no longer open it.',
        ], 'Open My servers', url('/my-servers'));
        OrionHosting::tellOwner('"'.$server->name.'" ('.$row->plan_name.') was given by '.$from->username.' to '.$me->username.'.');

        return new JsonResponse(['ok' => true, 'taken' => true, 'identifier' => $server->uuidShort]);
    }

    public static function forget(int $serverId): void
    {
        if (Schema::hasTable(self::PREFS)) {
            DB::table(self::PREFS)->where('server_id', $serverId)->delete();
            DB::table(self::WATCH)->where('server_id', $serverId)->delete();
            DB::table(self::USAGE)->where('server_id', $serverId)->delete();
            DB::table(self::GIFTS)->where('server_id', $serverId)->delete();
        }
    }

    // ------------------------------------------------------------------ Annie (the Discord bot)

    public static function botKey(): string
    {
        $key = OrionHosting::setting('bot_key');
        if (strlen($key) < 40) {
            $key = Str::random(48);
            OrionHosting::saveSettings(['bot_key' => $key]);
        }

        return $key;
    }

    /** The door for Annie: GET /orion-hosting/bot/servers?discord=ID and /orion-hosting/bot/power?discord=&server=&signal= */
    public static function bot(Request $request, string $what): JsonResponse
    {
        OrionHosting::ready();
        $given = (string) ($request->bearerToken() ?? '');
        if ($given === '' || ! hash_equals(self::botKey(), $given)) {
            return new JsonResponse(['error' => 'not found'], 404);
        }
        $headers = ['Cache-Control' => 'no-store'];
        if ($what === 'news') {      // version 2.5: DMs for Annie to send (OrionHostingWatch.php)
            return new JsonResponse(['news' => OrionHostingWatch::news()], 200, $headers);
        }
        if ($what === 'fallback') {  // version 2.6: annie.monster lost (?on=1) or back (?on=0); sent by sitewatch
            OrionHosting::saveSettings(['site_fallback' => $request->query('on') === '1' ? '1' : '']);
            OrionHostingWatch::syncFallback();

            return new JsonResponse(['ok' => true, 'fallback' => OrionHostingWatch::fallback()], 200, $headers);
        }
        if ($what === 'report') {    // version 2.5: the panel's part of the morning report
            return new JsonResponse(OrionHostingWatch::report(), 200, $headers);
        }
        $discord = (string) $request->query('discord', '');
        if (! preg_match('/^\d{15,22}$/', $discord)) {
            return new JsonResponse(['error' => 'discord id'], 422, $headers);
        }
        $userId = DB::table('social_logins')->where('provider', 'discord')->where('provider_user_id', $discord)->value('user_id');
        $user = $userId ? User::query()->find($userId) : null;
        if ($user === null) {
            return new JsonResponse(['linked' => false, 'site' => url('/my-servers')], 200, $headers);
        }
        $reachable = function () use ($user): array {
            $own = Server::query()->where('owner_id', $user->id)->orderBy('name')->get();
            $shared = Server::query()->whereIn('id', DB::table(OrionHostingShare::TABLE)->where('user_id', $user->id)->pluck('server_id')->all())->orderBy('name')->get();

            return [$own, $shared];
        };
        if ($what === 'power') {
            $key = 'orion-hosting:botpower:'.$user->id;
            if (RateLimiter::tooManyAttempts($key, 10)) {
                return new JsonResponse(['ok' => false, 'why' => 'Too many presses. Wait a minute.'], 200, $headers);
            }
            RateLimiter::hit($key, 60);
            $signal = (string) $request->query('signal');
            [$own, $shared] = $reachable();
            $server = $own->merge($shared)->first(fn ($s) => $s->uuidShort === (string) $request->query('server'));
            if ($server === null || ! in_array($signal, ['start', 'stop', 'restart'], true)) {
                return new JsonResponse(['ok' => false, 'why' => 'That server was not found.'], 200, $headers);
            }
            if ($server->isSuspended() || $server->status !== null) {
                return new JsonResponse(['ok' => false, 'why' => $server->isSuspended() ? 'It is suspended. Renew it on My servers first.' : 'It is busy right now. Try again in a minute.'], 200, $headers);
            }
            try {
                app(DaemonPowerRepository::class)->setServer($server)->send($signal);
            } catch (\Throwable $e) {
                return new JsonResponse(['ok' => false, 'why' => 'The machine did not answer. Try again in a minute.'], 200, $headers);
            }
            self::mark((int) $server->id);
            if ($signal !== 'stop') {
                DB::table(OrionHostingSleep::TABLE)->where('server_id', $server->id)->whereNotNull('asleep_at')->update(['asleep_at' => null, 'woke_at' => now(), 'woke_by' => 'discord']);
            }
            Log::info('orion-hosting: '.$user->username.' pressed '.$signal.' on "'.$server->name.'" from Discord.');

            return new JsonResponse(['ok' => true, 'signal' => $signal, 'name' => $server->name], 200, $headers);
        }

        [$own, $shared] = $reachable();
        $list = [];
        foreach ([['owner', $own], ['shared', $shared]] as [$role, $servers]) {
            foreach ($servers->take(15) as $server) {
                $row = DB::table(OrionHosting::SERVERS)->where('server_id', $server->id)->first();
                $state = 'unknown';
                $memory = 0;
                if ($server->isSuspended()) {
                    $state = 'suspended';
                } elseif ($server->status !== null) {
                    $state = (string) $server->status;
                } else {
                    try {
                        $d = app(DaemonServerRepository::class)->setServer($server)->getDetails();
                        $state = (string) ($d['state'] ?? 'unknown');
                        $memory = (int) round(((float) ($d['utilization']['memory_bytes'] ?? 0)) / 1048576);
                    } catch (\Throwable) {
                        $state = 'unreachable';
                    }
                    if ($state === 'offline' && DB::table(OrionHostingSleep::TABLE)->where('server_id', $server->id)->whereNotNull('asleep_at')->exists()) {
                        $state = 'asleep';
                    }
                }
                $until = $row && $row->paid_until ? Carbon::parse($row->paid_until) : null;
                $list[] = [
                    'id' => $server->uuidShort,
                    'name' => $server->name,
                    'role' => $role,
                    'owner' => $role === 'shared' ? (string) User::query()->whereKey($server->owner_id)->value('username') : '',
                    'plan' => $row->plan_name ?? '',
                    'state' => $state,
                    'memory' => $memory,
                    'memory_max' => (int) $server->memory,
                    'until' => $until ? $until->timestamp : null,
                    'renew' => $until !== null && $until->lte(now()->addDays(OrionHosting::days('renew_window'))),
                ];
            }
        }

        return new JsonResponse(['linked' => true, 'username' => $user->username, 'servers' => $list, 'site' => url('/my-servers')], 200, $headers);
    }
}
