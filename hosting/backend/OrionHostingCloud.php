<?php

/*
 * Orion Hosting version 2.4: free VPS machines made at Oracle by themselves.
 *
 * Two switches under Admin -> Hosting -> Settings -> Free VPS:
 *
 *   Approving    "by hand" (default): a free VPS request waits under Orders until the owner presses
 *                Approve. "automatic": it is approved the moment it is asked (stock, Discord, Google
 *                and one-per-member are still checked).
 *   Making       "at Oracle" (default): once approved, the machine is made at Oracle by itself and the
 *                member gets the login by mail. "by hand": the old way, the owner makes it and types
 *                the address and login under VPS.
 *
 * The panel itself holds NO Oracle key. The work is done by the helper orion-cloud (cloud/orion-cloud.cjs)
 * on a small helper server, which holds the Oracle account's key. It asks
 * /orion-hosting/cloud/next with its own key (setting "cloud_key"), does the job and reports to
 * /orion-hosting/cloud/done. The helper refuses anything but the free 1 GB machine
 * (VM.Standard.E2.1.Micro), never makes more than its own limit, checks the account's free disk
 * first, and only ever stops, starts or deletes machines it made itself (marked "orion-vps").
 *
 * Jobs:   make    approve -> machine made -> address saved, free days start, member mailed
 *         stop    a free VPS that was not renewed (lifecycle)
 *         start   renewed after it was stopped
 *         delete  not renewed for "delete_days" after the end, or the owner pressed Remove;
 *                 when done the VPS leaves the list and its place goes back into stock
 *
 * VPS table columns added here: cloud (1 = made at Oracle by the helper), cloud_note (what the
 * helper is doing, or why it failed). stage 3 = being deleted.
 */

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class OrionHostingCloud
{
    public const JOBS = 'orion_hosting_cloud_jobs';
    public const SYSTEM = 'Ubuntu 24.04';      // when the member picked a system the helper cannot make
    public const LOGIN = 'ubuntu';
    /** The systems the helper can make on the free machine, first = the default, with their login name. */
    public const SYSTEMS = ['Ubuntu 24.04' => 'ubuntu', 'Ubuntu 26.04' => 'ubuntu', 'Ubuntu 22.04' => 'ubuntu', 'Oracle Linux 9' => 'opc'];
    private const WORDS = ['make' => 'Being made at Oracle', 'stop' => 'Being switched off', 'start' => 'Being switched on', 'delete' => 'Being deleted at Oracle'];

    private static bool $checked = false;

    public static function ready(): void
    {
        if (self::$checked) {
            return;
        }
        self::$checked = true;
        if (! Schema::hasTable(self::JOBS)) {
            Schema::create(self::JOBS, function (Blueprint $t): void {
                $t->bigIncrements('id');
                $t->unsignedInteger('vps_id')->index();
                $t->string('action', 10);                       // make | stop | start | delete
                $t->string('state', 10)->default('waiting');    // waiting | working | done | failed
                $t->string('note', 200)->default('');
                $t->timestamp('created_at')->nullable();
                $t->timestamp('started_at')->nullable();
                $t->timestamp('finished_at')->nullable();
                $t->index(['state', 'id']);
            });
        }
        if (! Schema::hasColumn(OrionHostingVps::TABLE, 'cloud')) {
            Schema::table(OrionHostingVps::TABLE, function (Blueprint $t): void {
                $t->unsignedTinyInteger('cloud')->default(0);
                $t->string('cloud_note', 200)->default('');
            });
        }
    }

    /** The helper's key. Made the first time it is asked for. */
    public static function key(): string
    {
        $key = OrionHosting::setting('cloud_key');
        if (strlen($key) < 40) {
            $key = Str::random(48);
            OrionHosting::saveSettings(['cloud_key' => $key]);
        }

        return $key;
    }

    /** Free VPS are made at Oracle by the helper (default), not by hand. */
    public static function makesFree(): bool
    {
        return OrionHosting::setting('vps_free_make') !== 'hand';
    }

    /** Free VPS requests are approved the moment they are asked. Off by default. */
    public static function approvesFree(): bool
    {
        return OrionHosting::setting('vps_free_approve') === 'auto';
    }

    /** Seconds since the helper last asked, or null. */
    public static function seen(): ?int
    {
        $at = Cache::get('orion-hosting:cloud-helper');

        return $at ? time() - (int) $at : null;
    }

    public static function password(): string
    {
        $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $out = '';
        for ($i = 0; $i < 18; $i++) {
            $out .= $chars[random_int(0, strlen($chars) - 1)];
        }

        return $out;
    }

    /** Puts a job on the list. A job still waiting for the same VPS is replaced (stop, then start = start). */
    public static function queue(int $vpsId, string $action): void
    {
        self::ready();
        DB::table(self::JOBS)->where('vps_id', $vpsId)->where('state', 'waiting')
            ->update(['state' => 'failed', 'note' => 'Replaced by a newer job.', 'finished_at' => now()]);
        DB::table(self::JOBS)->insert(['vps_id' => $vpsId, 'action' => $action, 'state' => 'waiting', 'created_at' => now()]);
        DB::table(OrionHostingVps::TABLE)->where('id', $vpsId)->update(['cloud_note' => self::WORDS[$action].' (waiting for the helper).', 'updated_at' => now()]);
    }

    /** True while a job of this kind is waiting or being done for the VPS. */
    public static function busy(int $vpsId, string $action): bool
    {
        self::ready();

        return DB::table(self::JOBS)->where('vps_id', $vpsId)->where('action', $action)->whereIn('state', ['waiting', 'working'])->exists();
    }

    /** The last job of a VPS, for the owner's list. */
    public static function last(int $vpsId): ?object
    {
        self::ready();

        return DB::table(self::JOBS)->where('vps_id', $vpsId)->orderByDesc('id')->first();
    }

    // ------------------------------------------------------------------ the helper on the helper server

    /** GET /orion-hosting/cloud/{ping|next|done} with the helper's key. Anything else gets "not found". */
    public static function api(Request $request, string $what): JsonResponse
    {
        OrionHosting::ready();
        self::ready();
        $given = (string) ($request->bearerToken() ?? '');
        if ($given === '' || ! hash_equals(self::key(), $given)) {
            return new JsonResponse(['error' => 'not found'], 404);
        }
        Cache::put('orion-hosting:cloud-helper', time(), 3600);
        // a job that never reported back (the helper restarted half way): failed after 40 minutes
        foreach (DB::table(self::JOBS)->where('state', 'working')->where('started_at', '<', now()->subMinutes(40))->get() as $stale) {
            self::done((int) $stale->id, false, '', 'The helper stopped half way. Press "Make it again" (or Remove) to try once more.');
        }
        if ($what === 'ping') {
            return new JsonResponse(['ok' => true]);
        }
        if ($what === 'next') {
            return new JsonResponse(['job' => self::next()]);
        }
        if ($what === 'done') {
            self::done((int) $request->query('job', 0), $request->boolean('ok'), (string) $request->query('address', ''), mb_substr((string) $request->query('note', ''), 0, 180));

            return new JsonResponse(['ok' => true]);
        }

        return new JsonResponse(['error' => 'not found'], 404);
    }

    private static function next(): ?array
    {
        if (DB::table(self::JOBS)->where('state', 'working')->exists()) {
            return null;      // one at a time
        }
        foreach (DB::table(self::JOBS)->where('state', 'waiting')->orderBy('id')->limit(5)->get() as $job) {
            $row = DB::table(OrionHostingVps::TABLE)->where('id', $job->vps_id)->first();
            if ($row === null || (int) $row->cloud !== 1) {
                if ($job->action === 'delete' && $row === null) {
                    // removed from the list already: the machine may still be there, so the job still runs
                } else {
                    DB::table(self::JOBS)->where('id', $job->id)->update(['state' => 'failed', 'note' => 'That VPS is not one made at Oracle.', 'finished_at' => now()]);

                    continue;
                }
            }
            $out = ['id' => (int) $job->id, 'action' => (string) $job->action, 'vps' => (int) $job->vps_id];
            if ($job->action === 'make') {
                $out['os'] = isset(self::SYSTEMS[$row->os]) ? (string) $row->os : self::SYSTEM;
                if ((int) $row->stage === 3) {
                    DB::table(self::JOBS)->where('id', $job->id)->update(['state' => 'failed', 'note' => 'It is being deleted.', 'finished_at' => now()]);

                    continue;
                }
                try {
                    $out['password'] = (string) decrypt((string) $row->secret);
                } catch (\Throwable) {
                    $out['password'] = '';
                }
                if (! preg_match('/^[A-Za-z0-9]{12,40}$/', $out['password'])) {
                    $password = self::password();
                    DB::table(OrionHostingVps::TABLE)->where('id', $row->id)->update(['secret' => encrypt($password)]);
                    $out['password'] = $password;
                }
                $out['login'] = self::SYSTEMS[$out['os']];
            }
            DB::table(self::JOBS)->where('id', $job->id)->where('state', 'waiting')->update(['state' => 'working', 'started_at' => now()]);
            if ($row !== null) {
                DB::table(OrionHostingVps::TABLE)->where('id', $row->id)->update(['cloud_note' => self::WORDS[$job->action].' now.']);
            }

            return $out;
        }

        return null;
    }

    private static function done(int $jobId, bool $ok, string $address, string $note): void
    {
        $job = DB::table(self::JOBS)->where('id', $jobId)->first();
        if ($job === null || in_array($job->state, ['done', 'failed'], true)) {
            return;
        }
        DB::table(self::JOBS)->where('id', $jobId)->update(['state' => $ok ? 'done' : 'failed', 'note' => mb_substr($ok ? '' : $note, 0, 200), 'finished_at' => now()]);
        $row = DB::table(OrionHostingVps::TABLE)->where('id', $job->vps_id)->first();
        $name = $row !== null ? '"'.$row->name.'"' : 'VPS #'.$job->vps_id;
        Log::info('orion-hosting: cloud job '.$job->action.' for '.$name.' '.($ok ? 'done' : 'failed: '.$note));
        $note = $note !== '' ? $note : 'no reason given';

        try {
            if ($job->action === 'delete') {
                if (! $ok) {
                    if ($row !== null) {
                        DB::table(OrionHostingVps::TABLE)->where('id', $row->id)->update(['cloud_note' => 'Could not be deleted at Oracle: '.$note]);
                    }
                    OrionHosting::tellOwner('**Free VPS '.$name.' could NOT be deleted at Oracle**: '.$note.' Press Remove again under Admin -> Hosting -> VPS, or delete it in the Oracle console (its name starts with orion-vps-).');

                    return;
                }
                if ($row !== null) {
                    OrionHostingVps::forget((int) $row->id);
                }
                OrionHosting::tellOwner('Free VPS '.$name.' was deleted at Oracle and is off the list. Its place is back in the stock.');

                return;
            }
            if ($row === null) {
                return;
            }
            $user = User::query()->find($row->user_id);
            if ($job->action === 'make') {
                if ((int) $row->stage === 3) {
                    return;
                }
                if (! $ok || ! filter_var($address, FILTER_VALIDATE_IP)) {
                    $why = $ok ? 'it came back without an address' : $note;
                    DB::table(OrionHostingVps::TABLE)->where('id', $row->id)->update(['cloud_note' => 'Could not be made: '.mb_substr($why, 0, 170)]);
                    OrionHosting::tellOwner('**Free VPS '.$name.' could not be made at Oracle**: '.$why.' Press "Make it again" under Admin -> Hosting -> VPS, set it up by hand, or Remove it. The member still sees "being set up".');

                    return;
                }
                $line = OrionHostingVps::ready((int) $row->id, $address, self::SYSTEMS[$row->os] ?? self::LOGIN, '');
                DB::table(OrionHostingVps::TABLE)->where('id', $row->id)->update(['cloud_note' => '']);
                OrionHosting::tellOwner('Free VPS '.$name.' was made at Oracle: '.$address.'. '.$line);

                return;
            }
            if ($job->action === 'stop') {
                DB::table(OrionHostingVps::TABLE)->where('id', $row->id)->update(['cloud_note' => $ok ? 'Switched off (not renewed).' : 'Could not be switched off: '.$note]);
                if (! $ok) {
                    OrionHosting::tellOwner('**Free VPS '.$name.' could not be switched off at Oracle**: '.$note);
                }

                return;
            }
            if ($job->action === 'start') {
                $data = ['cloud_note' => $ok ? '' : 'Could not be switched on: '.$note];
                if ($ok && filter_var($address, FILTER_VALIDATE_IP) && $address !== (string) $row->address) {
                    $data['address'] = $address;
                    if ($user !== null) {
                        OrionHostingWatch::alert($user, 'Your free VPS "'.$row->name.'" has a new address', [
                            'Your free VPS **'.$row->name.'** is running again, at a new address: **'.$address.'**',
                            'To connect: `ssh '.$row->login.'@'.$address.'`',
                        ], 'Open My servers', url('/my-servers'));
                    }
                }
                DB::table(OrionHostingVps::TABLE)->where('id', $row->id)->update($data);
                if (! $ok) {
                    OrionHosting::tellOwner('**Free VPS '.$name.' could not be switched on again at Oracle**: '.$note.' The member renewed it, so start it in the Oracle console.');
                }
            }
        } catch (\Throwable $e) {
            Log::warning('orion-hosting: cloud job '.$jobId.' result could not be used: '.$e->getMessage());
        }
    }

    // ------------------------------------------------------------------ the owner's page

    /** The "Free VPS" part of Settings. */
    public static function settingsPart(): string
    {
        $e = fn ($t) => htmlspecialchars((string) $t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $seen = self::seen();
        $pill = '<span class="pill '.($seen !== null && $seen < 180 ? 'ok' : 'bad').'">helper: '.($seen === null ? 'not answering' : ($seen < 180 ? 'answering' : 'last seen '.(int) round($seen / 60).' min ago')).'</span>';
        $approve = self::approvesFree() ? 'auto' : 'hand';
        $make = self::makesFree() ? 'oracle' : 'hand';
        $opt = fn (string $value, string $now, string $label) => '<option value="'.$value.'"'.($value === $now ? ' selected' : '').'>'.$e($label).'</option>';

        return OrionHostingAdminMore::group('set-vps', 'Free VPS', 'How free VPS requests are handled. Paid VPS orders are not changed by this: you still make those by hand.',
            '<p>'.$pill.'</p>'
            .'<div class="fields">'
            .'<label class="f"><span>Approving a request</span><select name="vps_free_approve">'.$opt('hand', $approve, 'By hand: I press Approve').$opt('auto', $approve, 'Automatic: approved at once').'</select></label>'
            .'<label class="f"><span>Making the machine</span><select name="vps_free_make">'.$opt('oracle', $make, 'Automatic at Oracle').$opt('hand', $make, 'By hand: I make it and type the login').'</select></label>'
            .'</div>'
            .'<p class="hint">Automatic at Oracle: a free 1 GB machine (with the system the member picked) is made on the Oracle account within a few minutes of approving, and the member gets the login by mail. When it is not renewed it is switched off, and deleted '.(int) OrionHosting::days('delete_days', 0).' days later. Only free machines are ever made, at most as many as the helper allows (its own limit, now 1), and never when the account\'s free disk is used up. Stock still decides how many requests can come in.</p>'
            .'<details><summary>The helper</summary><p class="hint" style="margin-top:8px">It runs on the helper server (<code>systemctl status orion-cloud</code>, <code>node /opt/orion-cloud/orion-cloud.cjs look</code>). To set it up again: copy the folder <code>hosting/cloud</code> there and run<br><code>sudo sh install-cloud.sh '.$e(rtrim((string) config('app.url'), '/')).' '.$e(self::key()).'</code><br>The long word is this panel\'s cloud key: keep it to yourself.</p></details>');
    }
}
