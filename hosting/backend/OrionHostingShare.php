<?php

/*
 * Orion Hosting: "Manage" and "Share" on My servers (version 1.8).
 *
 *   Manage   a small box on each of a member's servers: is it running, memory, CPU, disk, how long
 *            it has been up, its address, and Start / Restart / Stop. No need to open the panel.
 *   Share    the owner gives another member (by username or email) a share of a server. It then
 *            shows on that member's My servers under "Shared with you": they can renew it (a free
 *            renewal, or a renewal order that THEY pay) and use Start / Restart / Stop. They never
 *            see the owner's email, the server's address or anything else about the owner except
 *            the username. Reminders and receipts about the server keep going to the owner; the
 *            owner also gets a mail when someone else renewed it. A share gives NO panel access.
 *            The owner can take a share away; a member can leave a share.
 *
 * Table orion_hosting_shares: server_id, user_id (who it is shared with), added_by, created_at.
 */

use App\Exceptions\DisplayException;
use App\Models\Server;
use App\Models\User;
use App\Repositories\Agent\DaemonPowerRepository;
use App\Repositories\Agent\DaemonServerRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;

class OrionHostingShare
{
    public const TABLE = 'orion_hosting_shares';
    public const MAX = 5;           // people one server can be shared with

    public static function ready(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $t): void {
                $t->increments('id');
                $t->unsignedInteger('server_id')->index();
                $t->unsignedInteger('user_id')->index();
                $t->unsignedInteger('added_by');
                $t->timestamp('created_at')->nullable();
                $t->unique(['server_id', 'user_id']);
            });
        }
    }

    /** Is this server shared with this member? */
    public static function sharedWith(int $serverId, int $userId): bool
    {
        return DB::table(self::TABLE)->where('server_id', $serverId)->where('user_id', $userId)->exists();
    }

    /**
     * The server behind an identifier, if this member owns it or it is shared with them.
     * Returns [server, 'owner'|'shared'].
     */
    public static function reach(Request $request, string $identifier, bool $ownerOnly = false): array
    {
        OrionHosting::ready();
        $user = $request->user();
        $server = Server::query()->where('uuidShort', $identifier)->first();
        if ($server !== null && (int) $server->owner_id === (int) $user->id) {
            return [$server, 'owner'];
        }
        if ($server !== null && ! $ownerOnly && self::sharedWith((int) $server->id, (int) $user->id)) {
            return [$server, 'shared'];
        }
        throw new DisplayException($server !== null && $ownerOnly && self::sharedWith((int) $server->id, (int) $user->id)
            ? 'Only the owner of this server can do that.'
            : 'That server was not found.');
    }

    // ------------------------------------------------------------------ manage

    /** GET /servers/{id}/details: how the server is doing right now. */
    public static function details(Request $request, string $identifier): JsonResponse
    {
        [$server, $role] = self::reach($request, $identifier);
        $state = 'unknown';
        $use = [];
        try {
            $d = app(DaemonServerRepository::class)->setServer($server)->getDetails();
            $state = (string) ($d['state'] ?? 'unknown');
            $use = (array) ($d['utilization'] ?? []);
        } catch (\Throwable $e) {
            $state = 'unreachable';
        }
        if ($server->isSuspended()) {
            $state = 'suspended';
        } elseif ($server->status !== null) {
            $state = (string) $server->status;      // installing, restoring a backup, ...
        } elseif ($state === 'offline' && DB::table(OrionHostingSleep::TABLE)->where('server_id', $server->id)->whereNotNull('asleep_at')->exists()) {
            $state = 'asleep';
        }
        $mb = fn ($bytes) => (int) round(((float) $bytes) / 1048576);
        $uptime = (int) ($use['uptime'] ?? 0);
        $out = [
            'role' => $role,
            'name' => $server->name,
            'state' => $state,
            'memory_used' => $mb($use['memory_bytes'] ?? 0),
            'memory_max' => (int) $server->memory,
            'cpu' => round((float) ($use['cpu_absolute'] ?? 0), 1),
            'cpu_max' => (int) $server->cpu,
            'disk_used' => $mb($use['disk_bytes'] ?? 0),
            'disk_max' => (int) $server->disk,
            'uptime' => $state === 'running' && $uptime > 0 ? self::ago((int) round($uptime / 1000)) : '',
            'can_power' => ! $server->isSuspended() && $server->status === null,
        ];
        if ($role === 'owner') {
            // only the owner sees how to reach it and who else has a share
            $alloc = $server->allocation;
            $out['address'] = $alloc ? (($alloc->ip_alias ?: $alloc->ip).':'.$alloc->port) : '';
            $out['shares'] = DB::table(self::TABLE.' as s')->join('users as u', 'u.id', '=', 's.user_id')
                ->where('s.server_id', $server->id)->orderBy('u.username')->get(['u.id', 'u.username'])
                ->map(fn ($r) => ['id' => (int) $r->id, 'username' => (string) $r->username])->all();
            $out['max_shares'] = self::MAX;
        } else {
            $out['owner'] = (string) User::query()->whereKey($server->owner_id)->value('username');
        }

        return new JsonResponse($out);
    }

    private static function ago(int $seconds): string
    {
        if ($seconds < 3600) {
            return max(1, intdiv($seconds, 60)).' min';
        }
        if ($seconds < 86400) {
            return intdiv($seconds, 3600).' h '.intdiv($seconds % 3600, 60).' min';
        }

        return intdiv($seconds, 86400).' d '.intdiv($seconds % 86400, 3600).' h';
    }

    /** POST /servers/{id}/power  {signal: start|restart|stop} */
    public static function power(Request $request, string $identifier): JsonResponse
    {
        [$server, $role] = self::reach($request, $identifier);
        $signal = (string) $request->input('signal');
        if (! in_array($signal, ['start', 'restart', 'stop'], true)) {
            throw new DisplayException('Start, Restart or Stop.');
        }
        if ($server->isSuspended()) {
            throw new DisplayException('This server is suspended. Renew it first.');
        }
        if ($server->status !== null) {
            throw new DisplayException('This server is busy ('.$server->status.'). Try again in a minute.');
        }
        $key = 'orion-hosting:power:'.$request->user()->id;
        if (RateLimiter::tooManyAttempts($key, 12)) {
            throw new DisplayException('That was a lot of presses. Wait a minute and try again.');
        }
        RateLimiter::hit($key, 60);
        OrionHostingCare::mark((int) $server->id);
        app(DaemonPowerRepository::class)->setServer($server)->send($signal);
        if ($signal !== 'stop') {
            // started by hand while asleep: it is not asleep any more (the sleep helper follows within 20 seconds)
            DB::table(OrionHostingSleep::TABLE)->where('server_id', $server->id)->whereNotNull('asleep_at')->update(['asleep_at' => null, 'woke_at' => now(), 'woke_by' => 'button']);
        }
        if ($role === 'shared') {
            Log::info('orion-hosting: '.$request->user()->username.' pressed '.$signal.' on shared server "'.$server->name.'".');
        }

        return new JsonResponse(['ok' => true, 'signal' => $signal]);
    }

    // ------------------------------------------------------------------ share

    /** POST /servers/{id}/share  {who: username or email}: the owner shares the server. */
    public static function add(Request $request, string $identifier): JsonResponse
    {
        [$server] = self::reach($request, $identifier, true);
        $owner = $request->user();
        OrionHosting::limit($owner);
        $who = trim((string) $request->input('who'));
        if ($who === '') {
            throw new DisplayException('Type the username or email of the member.');
        }
        $friend = User::query()->where('username', $who)->orWhere('email', $who)->first();
        if ($friend === null) {
            // same answer whether the email exists or not would hide accounts, but the member has to
            // know whether it worked: we only say "not found", never anything about the account
            throw new DisplayException('No member with that username or email. They need an account here first.');
        }
        if ((int) $friend->id === (int) $owner->id) {
            throw new DisplayException('That is you.');
        }
        if (self::sharedWith((int) $server->id, (int) $friend->id)) {
            throw new DisplayException('It is shared with '.$friend->username.' already.');
        }
        if (DB::table(self::TABLE)->where('server_id', $server->id)->count() >= self::MAX) {
            throw new DisplayException('A server can be shared with '.self::MAX.' people at most.');
        }
        DB::table(self::TABLE)->insert(['server_id' => $server->id, 'user_id' => $friend->id, 'added_by' => $owner->id, 'created_at' => now()]);
        OrionHosting::mail($friend, $owner->username.' shared a server with you', [
            '**'.$owner->username.'** shared the server **'.$server->name.'** with you.',
            'You find it on "My servers" under "Shared with you". You can see how it is doing, start and stop it, and renew it.',
        ], 'Open my servers', url('/my-servers'));

        return new JsonResponse(['ok' => true, 'username' => $friend->username]);
    }

    /** POST /servers/{id}/share/{user}/remove: the owner takes a share away, or a member leaves one. */
    public static function remove(Request $request, string $identifier, int $userId): JsonResponse
    {
        [$server, $role] = self::reach($request, $identifier);
        if ($role === 'shared' && $userId !== (int) $request->user()->id) {
            throw new DisplayException('Only the owner of this server can do that.');
        }
        DB::table(self::TABLE)->where('server_id', $server->id)->where('user_id', $userId)->delete();

        return new JsonResponse(['ok' => true]);
    }

    /** For My servers: the servers other members shared with this one. Nothing about the owner but the username. */
    public static function list(User $user, array $plans, array $pendingFor): array
    {
        $out = [];
        $window = OrionHosting::days('renew_window');
        foreach (DB::table(self::TABLE)->where('user_id', $user->id)->orderBy('id')->get() as $share) {
            $server = Server::query()->find($share->server_id);
            if ($server === null) {
                continue;
            }
            $row = DB::table(OrionHosting::SERVERS)->where('server_id', $server->id)->first();
            $until = $row && $row->paid_until ? Carbon::parse($row->paid_until) : null;
            $state = 'ok';
            $line = '';
            $canRenew = false;
            if ($row === null) {
                $line = 'Not on a plan: nothing to renew.';
            } elseif ($until === null) {
                $line = 'Renewing is off for this server: it has no end date.';
            } elseif ((int) $row->stage === 2) {
                $state = 'suspended';
                $line = 'Suspended: not renewed. Renew it to bring it back.';
                $canRenew = true;
            } elseif ($until->isPast() || $until->lte(now()->addDays($window))) {
                $state = 'due';
                $line = ($until->isPast() ? 'Ended ' : 'Ends ').$until->format('j M Y, H:i').'. You can renew it.';
                $canRenew = true;
            } else {
                $line = 'Good until '.$until->format('j M Y, H:i').'. You can renew from '.$until->copy()->subDays($window)->format('j M').'.';
            }
            $out[] = [
                'identifier' => $server->uuidShort,
                'name' => $server->name,
                'owner' => (string) User::query()->whereKey($server->owner_id)->value('username'),
                'plan' => $row->plan_name ?? '',
                'price' => $row ? OrionHosting::money((float) $row->price, (string) $row->currency) : '',
                'free' => $row ? (float) $row->price <= 0 : true,
                'state' => $state,
                'line' => $line,
                'can_renew' => $canRenew && ! DB::table(OrionHosting::ORDERS)->where('target_server_id', $server->id)->where('status', 'pending')->exists(),
                'order_waiting' => $pendingFor[(int) $server->id] ?? null,
                'sleep' => $row ? OrionHostingSleep::stateOf($row, $plans) : '',
            ];
        }

        return $out;
    }

    /** How many people a server is shared with (for the owner's card). */
    public static function count(int $serverId): int
    {
        return DB::table(self::TABLE)->where('server_id', $serverId)->count();
    }

    public static function forget(int $serverId): void
    {
        DB::table(self::TABLE)->where('server_id', $serverId)->delete();
    }

    /** The owner hears about a renewal someone else did for them. */
    public static function tellOwnerOfServer(Server $server, User $by, string $what): void
    {
        if ((int) $server->owner_id === (int) $by->id) {
            return;
        }
        $owner = User::query()->find($server->owner_id);
        if ($owner !== null) {
            OrionHosting::mail($owner, '"'.$server->name.'" was renewed by '.$by->username, [
                '**'.$by->username.'** (you shared the server with them) renewed **'.$server->name.'**.',
                $what,
            ], 'Open my servers', url('/my-servers'));
        }
    }
}
