<?php

// Orion Hosting: sleeping servers (added in version 1.7). OFF until the owner switches it on.
//
// A Minecraft server with nobody on it still holds its whole memory. With this on, a server that
// stays empty for some minutes is stopped ("asleep"), and started again the moment a player tries
// to join it. That lets many more servers share one machine.
//
// WHICH SERVERS. Only servers made through a plan, and only when the plan is ticked "Servers on
// this plan sleep when empty" (or the single server is set to "Sleeps" on the owner's page). A
// server set to "Never sleeps" is left alone. Servers made by hand in Admin -> Servers are not on
// a plan and are NEVER touched. Bots and VPS never sleep.
//
// HOW. The panel does not watch the servers itself. A small helper program runs on every machine
// that holds servers (folder hosting/sleep, service "orion-sleep"). Twice a minute it
// asks the panel for the list below, looks how many players each server has, and tells the panel
// "this one has been empty long enough" or "someone is knocking at this sleeping one". The panel
// then stops or starts the server the normal way, as if its owner pressed the button.
// No helper on a machine = nothing on that machine ever sleeps.
//
// The helper talks to two addresses (answered by OrionHostingGate, no login, but a key):
//   GET /orion-hosting/sleep/list?node=N              the servers to watch, and the settings
//   GET /orion-hosting/sleep/event?uuid=..&what=..    what = sleep | wake | awake

use App\Models\Server;
use App\Repositories\Agent\DaemonCommandRepository;
use App\Repositories\Agent\DaemonPowerRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class OrionHostingSleep
{
    /** One row per server that has ever slept: since when it sleeps (empty = awake), and some counting. */
    public const TABLE = 'orion_hosting_sleep';

    public static function ready(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $t): void {
                $t->unsignedInteger('server_id')->primary();
                $t->timestamp('asleep_at')->nullable();
                $t->timestamp('woke_at')->nullable();
                $t->unsignedInteger('sleeps')->default(0);
                $t->unsignedInteger('wakes')->default(0);
                $t->string('woke_by', 40)->default('');
            });
        }
        if (! Schema::hasColumn(OrionHosting::PLANS, 'sleeps')) {
            Schema::table(OrionHosting::PLANS, function (Blueprint $t): void {
                $t->boolean('sleeps')->default(false);
            });
        }
        if (! Schema::hasColumn(OrionHosting::SERVERS, 'sleep')) {
            Schema::table(OrionHosting::SERVERS, function (Blueprint $t): void {
                $t->tinyInteger('sleep')->nullable();      // empty = as its plan says, 0 = never, 1 = sleeps
            });
        }
    }

    /** The key the helper shows. Made the first time it is asked for. */
    public static function key(): string
    {
        $key = OrionHosting::setting('sleep_key');
        if (strlen($key) < 40) {
            $key = Str::random(48);
            OrionHosting::saveSettings(['sleep_key' => $key]);
        }

        return $key;
    }

    public static function minutes(): int
    {
        return max(3, min(720, (int) OrionHosting::setting('sleep_minutes')));
    }

    /** Is this row of a server on a plan one that sleeps when empty? (Its own setting first, then its plan's.) */
    public static function wants(object $row, array $plans): bool
    {
        $plan = $plans[(int) $row->plan_id] ?? null;
        // only Minecraft: a bot has no players to count
        $minecraft = $plan !== null ? ! in_array($plan->kind, ['bot', 'vps'], true) : null;
        if ($minecraft === false) {
            return false;
        }
        if ($row->sleep !== null) {
            return (int) $row->sleep === 1;
        }

        return $plan !== null && (bool) ($plan->sleeps ?? false);
    }

    /** Says in one word how a member's server stands: 'asleep', 'sleeps' (it will, when empty) or ''. */
    public static function stateOf(object $row, array $plans): string
    {
        if (DB::table(self::TABLE)->where('server_id', $row->server_id)->whereNotNull('asleep_at')->exists()) {
            return 'asleep';
        }

        return OrionHosting::on('sleep_on') && self::wants($row, $plans) ? 'sleeps' : '';
    }

    /** The servers on one machine the helper has to look at. */
    public static function servers(int $nodeId): array
    {
        $on = OrionHosting::on('sleep_on');
        $plans = [];
        foreach (OrionHosting::plans(true) as $plan) {
            $plans[(int) $plan->id] = $plan;
        }
        $minecraft = array_keys(OrionHosting::types('minecraft'));
        $asleep = DB::table(self::TABLE)->whereNotNull('asleep_at')->pluck('asleep_at', 'server_id')->all();
        $out = [];
        foreach (DB::table(OrionHosting::SERVERS)->get() as $row) {
            $since = $asleep[$row->server_id] ?? null;
            if ($since === null && (! $on || ! self::wants($row, $plans))) {
                continue;
            }
            $server = Server::query()->with('allocation')->find($row->server_id);
            if ($server === null || (int) $server->node_id !== $nodeId || $server->allocation === null) {
                continue;
            }
            // a plan that is gone: go by the server's type
            if (! isset($plans[(int) $row->plan_id]) && ! in_array((int) $server->egg_id, $minecraft, true)) {
                continue;
            }
            if ($server->isSuspended() || $server->status !== null) {
                // suspended, installing or being moved: not ours to start or stop
                if ($since !== null && $server->isSuspended()) {
                    DB::table(self::TABLE)->where('server_id', $server->id)->update(['asleep_at' => null]);
                }

                continue;
            }
            $out[] = [
                'uuid' => (string) $server->uuid,
                'name' => (string) $server->name,
                'port' => (int) $server->allocation->port,
                'asleep' => $since !== null,
                'asleep_for' => $since !== null ? max(0, (int) Carbon::parse($since)->diffInSeconds(now())) : 0,
            ];
        }

        return $out;
    }

    /**
     * For the burst helper: every server on one machine with its normal CPU limit and whether it gets
     * the bigger share when the machine is busy. Paid plans and the owner's own servers (not on a plan)
     * get the bigger share; free plans the normal one. A limit of 0 means "no limit": left alone.
     */
    public static function burstList(int $nodeId): array
    {
        $rows = DB::table(OrionHosting::SERVERS)->get()->keyBy('server_id');
        $out = [];
        foreach (Server::query()->where('node_id', $nodeId)->get() as $server) {
            $row = $rows[$server->id] ?? null;
            $out[] = [
                'uuid' => (string) $server->uuid,
                'cpu' => (int) $server->cpu,
                'paid' => $row === null || (float) $row->price > 0,
            ];
        }

        return $out;
    }

    /** When the helper on a machine last asked, as seconds ago (null = never, or over ten minutes ago). */
    public static function seen(int $nodeId): ?int
    {
        $at = (int) Cache::get('orion-hosting:sleep-helper:'.$nodeId, 0);

        return $at > 0 ? max(0, time() - $at) : null;
    }

    /** The door for the helper. Anything without the right key gets "not found". */
    public static function api(Request $request, string $what): JsonResponse
    {
        OrionHosting::ready();
        $given = (string) ($request->bearerToken() ?? '');
        if ($given === '' || ! hash_equals(self::key(), $given)) {
            return new JsonResponse(['error' => 'not found'], 404);
        }
        if ($what === 'proxies' || $what === 'proxy-done') {      // version 2.6: members' own domains (OrionHostingProxy.php)
            return OrionHostingProxy::machine($request, $what);
        }
        if ($what === 'burst') {      // version 2.10: the burst helper (burst/orion-burst.py)
            $node = (int) $request->query('node', 0);
            Cache::put('orion-hosting:burst-helper:'.$node, time(), 600);

            return new JsonResponse(['servers' => self::burstList($node)]);
        }
        if ($what === 'pregen') {     // version 2.11: a brand-new world is ready, build the land around spawn (Chunky)
            return self::pregen($request);
        }
        if ($what === 'backups') {    // version 2.11.1: the backup copy job on a machine without the panel's database
            return new JsonResponse(['backups' => self::backupList((int) $request->query('node', 0))]);
        }
        if ($what === 'watch') {      // version 2.5: the CPU watch on the machine (mining, full CPU)
            return OrionHostingWatch::machineEvent($request);
        }
        if ($what === 'list') {
            $node = (int) $request->query('node', 0);
            Cache::put('orion-hosting:sleep-helper:'.$node, time(), 600);

            return new JsonResponse([
                'on' => OrionHosting::on('sleep_on'),
                'minutes' => self::minutes(),
                'wake' => OrionHosting::on('sleep_wake'),
                'motd' => OrionHosting::setting('sleep_motd'),
                'kick' => OrionHosting::setting('sleep_kick'),
                'servers' => self::servers($node),
            ]);
        }

        $server = Server::query()->where('uuid', (string) $request->query('uuid'))->first();
        $row = $server ? DB::table(OrionHosting::SERVERS)->where('server_id', $server->id)->first() : null;
        if ($server === null || $row === null) {
            return new JsonResponse(['ok' => false, 'why' => 'not a server on a plan'], 200);
        }
        $event = (string) $request->query('what');
        $asleep = DB::table(self::TABLE)->where('server_id', $server->id)->whereNotNull('asleep_at')->exists();

        try {
            if ($event === 'sleep') {
                $plans = [];
                foreach (OrionHosting::plans(true) as $plan) {
                    $plans[(int) $plan->id] = $plan;
                }
                if ($asleep || ! OrionHosting::on('sleep_on') || ! self::wants($row, $plans) || $server->isSuspended() || $server->status !== null) {
                    return new JsonResponse(['ok' => false, 'why' => 'not to be put to sleep']);
                }
                OrionHostingCare::mark((int) $server->id);      // going to sleep is not a crash
                app(DaemonPowerRepository::class)->setServer($server)->send('stop');
                $had = DB::table(self::TABLE)->where('server_id', $server->id)->first();
                DB::table(self::TABLE)->updateOrInsert(['server_id' => $server->id], ['asleep_at' => now(), 'sleeps' => (int) ($had->sleeps ?? 0) + 1]);
                Log::info('orion-hosting: "'.$server->name.'" was empty for '.self::minutes().' minutes and went to sleep.');

                return new JsonResponse(['ok' => true]);
            }
            if ($event === 'wake') {
                if (! $asleep) {
                    return new JsonResponse(['ok' => false, 'why' => 'not asleep']);
                }
                if ($server->isSuspended()) {
                    DB::table(self::TABLE)->where('server_id', $server->id)->update(['asleep_at' => null]);

                    return new JsonResponse(['ok' => false, 'why' => 'suspended']);
                }
                $by = mb_substr(preg_replace('/[^A-Za-z0-9_.*-]/', '', (string) $request->query('by', '')) ?? '', 0, 40);
                app(DaemonPowerRepository::class)->setServer($server)->send('start');
                $had = DB::table(self::TABLE)->where('server_id', $server->id)->first();
                DB::table(self::TABLE)->where('server_id', $server->id)->update(['asleep_at' => null, 'woke_at' => now(), 'wakes' => (int) ($had->wakes ?? 0) + 1, 'woke_by' => $by]);
                Log::info('orion-hosting: "'.$server->name.'" was woken up'.($by !== '' ? ' by '.$by : '').'.');

                return new JsonResponse(['ok' => true]);
            }
            if ($event === 'awake') {
                // its owner started it by hand while it was asleep
                DB::table(self::TABLE)->where('server_id', $server->id)->update(['asleep_at' => null, 'woke_at' => now()]);

                return new JsonResponse(['ok' => true]);
            }
        } catch (\Throwable $e) {
            Log::warning('orion-hosting: sleep helper asked "'.$event.'" for "'.$server->name.'" and it failed: '.$e->getMessage());

            return new JsonResponse(['ok' => false, 'why' => 'the machine did not take the order'], 200);
        }

        return new JsonResponse(['ok' => false, 'why' => 'unknown'], 200);
    }

    /**
     * Version 2.11.1: the backups that exist on one machine, for its nightly copy job
     * (a script of the host's own, not in this repository). It needs each file's backup name to tell the
     * automatic daily backups (copied to outside storage) from the members' own ones,
     * and the server and owner names for the INDEX file. Only that machine's servers.
     */
    private static function backupList(int $node): array
    {
        if ($node <= 0) {
            return [];
        }
        return DB::table('backups')->join('servers', 'servers.id', '=', 'backups.server_id')->join('users', 'users.id', '=', 'servers.owner_id')
            ->where('servers.node_id', $node)->whereNull('backups.deleted_at')
            ->orderBy('servers.name')->orderBy('backups.completed_at')
            ->get(['backups.uuid', 'backups.name', 'backups.bytes', 'backups.is_successful', 'backups.completed_at', 'servers.name as server', 'users.username as owner'])
            ->map(fn ($b) => ['uuid' => $b->uuid, 'name' => $b->name, 'bytes' => (int) $b->bytes, 'ok' => (bool) $b->is_successful,
                'completed_at' => $b->completed_at ? (string) $b->completed_at : null, 'server' => $b->server, 'owner' => $b->owner])
            ->values()->all();
    }

    /**
     * Version 2.11: the burst helper saw a brand-new Paper/Purpur/Folia world that has finished its
     * first start (the install put Chunky in its plugins and left a ".orion-pregen" file). This asks
     * Chunky to build the land around spawn now, before players walk into it, so exploring does not
     * lag later. Only the console commands a member could type themselves.
     */
    private static function pregen(Request $request): JsonResponse
    {
        $server = Server::query()->where('uuid', (string) $request->query('uuid'))->first();
        if ($server === null || (int) $server->node_id !== (int) $request->query('node', 0)) {
            return new JsonResponse(['ok' => false, 'why' => 'no such server on that machine']);
        }
        if ($server->isSuspended() || $server->status !== null) {
            return new JsonResponse(['ok' => false, 'why' => 'not now']);
        }
        $radius = max(100, min(2000, (int) $request->query('radius', 750)));
        try {
            app(DaemonCommandRepository::class)->setServer($server)->send(['chunky spawn', 'chunky radius '.$radius, 'chunky start']);
        } catch (\Throwable $e) {
            return new JsonResponse(['ok' => false, 'why' => 'the machine did not take the order']);
        }
        Log::info('orion-hosting: "'.$server->name.'" is building the land around spawn (Chunky, radius '.$radius.').');

        return new JsonResponse(['ok' => true]);
    }

    /** A server is deleted: forget that it ever slept. */
    public static function forget(int $serverId): void
    {
        if (Schema::hasTable(self::TABLE)) {
            DB::table(self::TABLE)->where('server_id', $serverId)->delete();
        }
    }
}
