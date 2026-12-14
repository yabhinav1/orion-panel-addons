<?php

// Orion Hosting: the owner's page, the parts added in version 1.7 (coupon codes, longer periods,
// invites, the Discord customer role, sleeping servers, the help page text). OrionHostingAdmin.php
// builds the page and calls in here; the work itself is in OrionHostingDeals.php and
// OrionHostingSleep.php.

use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class OrionHostingAdminMore
{
    private static function e(mixed $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    // ------------------------------------------------------------------ settings

    /** The new settings, checked, added to what OrionHostingAdmin::settingsSave() already collected. */
    public static function settings(Request $r, array $values): array
    {
        foreach (['periods' => 300, 'invite_text' => 400, 'customer_role' => 30, 'sleep_motd' => 120, 'sleep_kick' => 160, 'help_text' => 12000, 'proxy_hosts' => 300, 'sftp_hosts' => 300] as $key => $max) {
            if ($r->has($key)) {
                $values[$key] = mb_substr(trim((string) $r->input($key)), 0, $max);
            }
        }
        foreach (['invite_days' => [1, 365], 'invite_max' => [0, 1000], 'sleep_minutes' => [3, 720], 'crash_restarts' => [1, 10], 'backup_hour' => [0, 23], 'free_busy_memory' => [50, 95], 'proxy_free_max' => [0, 10], 'proxy_paid_max' => [0, 20]] as $key => [$min, $max]) {
            if ($r->has($key)) {
                $values[$key] = (string) max($min, min($max, (int) $r->input($key)));
            }
        }
        if ($r->has('vps_free_approve')) {      // version 2.4 (OrionHostingCloud.php)
            $values['vps_free_approve'] = $r->input('vps_free_approve') === 'auto' ? 'auto' : 'hand';
        }
        if ($r->has('vps_free_make')) {
            $values['vps_free_make'] = $r->input('vps_free_make') === 'hand' ? 'hand' : 'oracle';
        }
        if ($r->has('invite_counts')) {
            $values['invite_counts'] = $r->input('invite_counts') === 'paid' ? 'paid' : 'server';
        }
        foreach (['invite_on', 'sleep_on', 'sleep_wake', 'crash_on', 'backup_on', 'public_on', 'tickets_on', 'gift_on', 'machine_warn', 'discord_dm', 'abuse_suspend', 'free_busy', 'login_alert', 'proxy_on', 'hide_admin'] as $key) {
            $values[$key] = $r->boolean($key) ? '1' : '0';
        }
        if (($values['customer_role'] ?? '') !== '' && ! preg_match('/^\d{15,22}$/', $values['customer_role'])) {
            throw new \InvalidArgumentException('The Discord role ID is a long number (right-click the role in Discord -> Copy Role ID). Leave it empty to switch the role off.');
        }
        if (isset($values['periods'])) {
            foreach (preg_split('/[\r\n,;]+/', $values['periods']) ?: [] as $line) {
                if (trim($line) !== '' && ! preg_match('/^\s*(\d{1,2})\s*[=:]\s*(\d{1,2})\s*%?\s*$/', $line)) {
                    throw new \InvalidArgumentException('Longer periods: write one per line as months=percent, for example 3=5 (3 months, 5% off). "'.trim($line).'" is not understood.');
                }
            }
        }

        return $values;
    }

    /** A switch: a setting that is on or off, with what it does in one line. */
    public static function sw(string $label, string $hint, string $name, bool $on): string
    {
        return '<label class="sw"><span class="txt"><b>'.self::e($label).'</b>'.($hint !== '' ? '<small>'.self::e($hint).'</small>' : '').'</span>'
            .'<input class="switch" type="checkbox" name="'.$name.'" value="1"'.($on ? ' checked' : '').'></label>';
    }

    /** One part of the settings screen (one tab). The intro may hold simple HTML. */
    public static function group(string $id, string $title, string $intro, string $body): string
    {
        return '<div class="sgroup" id="'.$id.'" data-title="'.self::e($title).'"><div class="shead"><h3>'.self::e($title).'</h3><p>'.$intro.'</p></div><div class="sbody">'.$body.'</div></div>';
    }

    /** The settings added in version 1.7, as parts for the settings screen. */
    public static function settingsParts(array $s): array
    {
        $e = [self::class, 'e'];
        $field = [OrionHostingAdmin::class, 'field'];
        $area = [OrionHostingAdmin::class, 'area'];

        $helpers = '';
        foreach (Node::query()->orderBy('id')->get(['id', 'name']) as $node) {
            $seen = OrionHostingSleep::seen((int) $node->id);
            $helpers .= '<span class="pill '.($seen !== null && $seen < 120 ? 'ok' : 'bad').'">helper on '.$e($node->name).': '.($seen === null ? 'not answering' : 'answering').'</span> ';
        }
        $asleep = (int) DB::table(OrionHostingSleep::TABLE)->whereNotNull('asleep_at')->count();
        $counts = $s['invite_counts'] === 'paid' ? 'paid' : 'server';

        return [
            'periods' => '<p class="hint">One line each, months=percent off. <code>3=5</code> = 3 months at once, 5% off, 3 times the days. Empty = one month only. Discount codes are under Coupons.</p>'
                .$area('Periods', 'periods', $s['periods'], 3, 300),

            'help' => $area('Help page (/help)', 'help_text', $s['help_text'], 14, 12000),

            'sleep' => self::group('sleeping', 'Sleeping', 'Empty Minecraft servers are stopped and wake up when a player joins, so more fit on a machine. Only servers on plans where you tick "sleep when empty". Your servers made by hand, bots and VPS never sleep.',
                '<p>'.$helpers.($asleep > 0 ? '<span class="pill">'.$asleep.' asleep now</span>' : '').'</p>'
                .self::sw('Sleeping is on', 'Off: no server is ever put to sleep.', 'sleep_on', OrionHosting::on('sleep_on'))
                .self::sw('Joining wakes the server', 'Off: its owner has to press Start. Bedrock players can never wake it.', 'sleep_wake', OrionHosting::on('sleep_wake'))
                .'<div class="fields" style="margin-top:18px">'.$field('Minutes empty before it sleeps', 'sleep_minutes', $s['sleep_minutes'], 'number', 'min="3" max="720"').'</div>'
                .$field('Server list text while asleep', 'sleep_motd', $s['sleep_motd'], 'text', 'maxlength="120"')
                .$field('Message for a player who joins', 'sleep_kick', $s['sleep_kick'], 'text', 'maxlength="160"')
                .'<details><summary>Adding the helper to another machine</summary><p class="hint" style="margin-top:8px">On the panel\'s own machine it comes with this add-on. On another machine: copy the folder <code>hosting/sleep</code> there and run<br><code>sudo sh install-helper.sh '.$e(rtrim((string) config('app.url'), '/')).' '.$e(OrionHostingSleep::key()).' MACHINE_NUMBER</code><br>The long word is this panel\'s helper key: keep it to yourself.</p></details>'),

            'invites' => self::group('set-invites', 'Invites and Discord role', 'Extra days for members who bring friends, and a Discord role for paying customers.',
                self::sw('Invites are on', 'Every member gets a link on My servers. Only new accounts count, once each.', 'invite_on', OrionHosting::on('invite_on'))
                .'<div class="fields" style="margin-top:18px">'
                .$field('Extra days for the inviter', 'invite_days', $s['invite_days'], 'number', 'min="1" max="365"')
                .'<label class="f"><span>Counts when the friend</span><select name="invite_counts"><option value="server"'.($counts === 'server' ? ' selected' : '').'>makes a server (free too)</option><option value="paid"'.($counts === 'paid' ? ' selected' : '').'>has a paid order approved</option></select></label>'
                .$field('Rewards per member in 30 days (0 = no limit)', 'invite_max', $s['invite_max'], 'number', 'min="0" max="1000"')
                .'</div>'
                .$area('Text in the invite box ({days} and {what} are filled in)', 'invite_text', $s['invite_text'], 2, 400)
                .'<h4>Discord role for paying customers</h4>'
                .'<p class="hint">Given when you approve a paid order, taken away when nothing paid is left. Their Discord must be connected. The join bot needs "Manage Roles", and its role must be ABOVE this one.</p>'
                .'<div class="fields">'.$field('Role ID (empty = off)', 'customer_role', $s['customer_role'], 'text', 'maxlength="22" placeholder="right-click the role -> Copy Role ID"').'</div>'),
        ];
    }

    // ------------------------------------------------------------------ coupon codes

    public static function couponAdd(Request $r): RedirectResponse
    {
        return OrionHostingAdmin::run(function () use ($r) {
            $code = strtoupper(trim((string) $r->input('code')));
            if (! preg_match('/^[A-Z0-9_-]{3,40}$/', $code)) {
                throw new \InvalidArgumentException('A code is 3 to 40 letters or digits, for example WELCOME10.');
            }
            $percent = (int) $r->input('percent');
            if ($percent < 1 || $percent > 100) {
                throw new \InvalidArgumentException('The percentage is between 1 and 100.');
            }
            if (DB::table(OrionHostingDeals::COUPONS)->where('code', $code)->exists()) {
                throw new \InvalidArgumentException('That code exists already.');
            }
            $kinds = array_values(array_intersect(['minecraft', 'bot', 'vps'], (array) $r->input('kinds', [])));
            $ends = null;
            if (trim((string) $r->input('ends')) !== '') {
                try {
                    $ends = Carbon::parse((string) $r->input('ends'))->endOfDay();
                } catch (\Throwable) {
                    throw new \InvalidArgumentException('The last day is not a date.');
                }
            }
            DB::table(OrionHostingDeals::COUPONS)->insert([
                'code' => $code,
                'percent' => $percent,
                'kinds' => count($kinds) === 3 ? '' : implode(',', $kinds),
                'max_uses' => max(0, min(1000000, (int) $r->input('max_uses', 0))),
                'per_user' => max(0, min(1000, (int) $r->input('per_user', 1))),
                'first_only' => $r->boolean('first_only') ? 1 : 0,
                'active' => 1,
                'ends_at' => $ends,
                'note' => mb_substr(trim((string) $r->input('note')), 0, 120),
                'created_at' => now(),
            ]);

            return 'Code '.$code.' ('.$percent.'% off) is made and works from now.';
        }, 'coupons');
    }

    public static function coupon(Request $r, int $id, string $what): RedirectResponse
    {
        return OrionHostingAdmin::run(function () use ($id, $what) {
            $row = DB::table(OrionHostingDeals::COUPONS)->where('id', $id)->first();
            if ($row === null) {
                throw new \InvalidArgumentException('That code is gone already.');
            }
            if ($what === 'delete') {
                DB::table(OrionHostingDeals::COUPONS)->where('id', $id)->delete();

                return 'Code '.$row->code.' is deleted. Orders that used it keep their price.';
            }
            DB::table(OrionHostingDeals::COUPONS)->where('id', $id)->update(['active' => $row->active ? 0 : 1]);

            return 'Code '.$row->code.' is switched '.($row->active ? 'off: nobody can use it until you switch it on again.' : 'on.');
        }, 'coupons');
    }

    /** The "Coupon codes" part of the page: the list, and the form for a new one. */
    public static function couponsBlock(): string
    {
        $e = [self::class, 'e'];
        $form = [OrionHostingAdmin::class, 'form'];
        $field = [OrionHostingAdmin::class, 'field'];
        $tick = [OrionHostingAdmin::class, 'tick'];
        $rows = '';
        foreach (DB::table(OrionHostingDeals::COUPONS)->orderByDesc('id')->get() as $c) {
            $used = DB::table(OrionHosting::ORDERS)->where('coupon', $c->code)->whereIn('status', ['pending', 'done'])->count();
            $over = $c->ends_at !== null && Carbon::parse($c->ends_at)->isPast();
            $limits = array_filter([
                (int) $c->max_uses > 0 ? $c->max_uses.' uses in all' : 'no limit in all',
                (int) $c->per_user > 0 ? $c->per_user.' per member' : 'no limit per member',
                $c->first_only ? 'first order only' : null,
                $c->kinds !== '' ? 'only: '.str_replace(',', ', ', $c->kinds) : null,
                $c->ends_at !== null ? 'until '.Carbon::parse($c->ends_at)->format('j M Y') : null,
            ]);
            $rows .= '<tr><td><b>'.$e($c->code).'</b>'.($c->note !== '' ? '<br><small>'.$e($c->note).'</small>' : '').'</td>'
                .'<td><b>'.(int) $c->percent.'%</b> off</td>'
                .'<td><small>'.$e(implode(' · ', $limits)).'</small></td>'
                .'<td>'.$used.' used<br><span class="pill '.($c->active && ! $over ? 'ok' : 'bad').'">'.($over ? 'ended' : ($c->active ? 'working' : 'switched off')).'</span></td>'
                .'<td class="acts">'.$form('/coupons/'.(int) $c->id.'/toggle', '<button class="btn small">'.($c->active ? 'Switch off' : 'Switch on').'</button>', 'inline')
                .$form('/coupons/'.(int) $c->id.'/delete', '<button class="btn red small" onclick="return confirm(\'Delete this code?\')">Delete</button>', 'inline').'</td></tr>';
        }
        $list = $rows === '' ? '<p class="muted">No codes yet.</p>' : '<div class="scroll"><table><tr><th>Code</th><th>Off</th><th>Rules</th><th>Used</th><th>What to do</th></tr>'.$rows.'</table></div>';
        $add = '<details class="add"><summary>+ Make a code</summary>'.$form('/coupons', '<div class="fields">'
            .$field('Code (members type this)', 'code', '', 'text', 'required maxlength="40" placeholder="WELCOME10" style="text-transform:uppercase"')
            .$field('Percent off', 'percent', 10, 'number', 'required min="1" max="100"')
            .$field('How often in all (0 = no limit)', 'max_uses', 0, 'number', 'min="0"')
            .$field('How often per member (0 = no limit)', 'per_user', 1, 'number', 'min="0"')
            .$field('Last day (empty = no end)', 'ends', '', 'date')
            .$field('Note for yourself', 'note', '', 'text', 'maxlength="120"')
            .'</div><div class="row"><span class="muted small">Works on:</span>'
            .'<label class="tick"><input type="checkbox" name="kinds[]" value="minecraft" checked> Minecraft plans</label>'
            .'<label class="tick"><input type="checkbox" name="kinds[]" value="bot" checked> Bot plans</label>'
            .'<label class="tick"><input type="checkbox" name="kinds[]" value="vps" checked> VPS plans</label>'
            .$tick('Only on a member\'s first order', 'first_only', false)
            .'<button class="btn main small">Make the code</button></div>').'</details>';

        return $list.$add;
    }

    /** The "Invites" lines under the coupon list: who invited whom, lately. */
    public static function invitesBlock(): string
    {
        $e = [self::class, 'e'];
        $rows = '';
        $list = DB::table(OrionHostingDeals::INVITES)->orderByDesc('id')->limit(20)->get();
        $names = User::query()->whereIn('id', $list->pluck('inviter_id')->merge($list->pluck('invited_id'))->unique()->all())->pluck('username', 'id');
        foreach ($list as $i) {
            $rows .= '<tr><td>'.$e($names[$i->inviter_id] ?? 'deleted member').'</td><td>'.$e($names[$i->invited_id] ?? 'deleted member').'</td>'
                .'<td><small>'.$e(Carbon::parse($i->created_at)->format('j M Y')).'</small></td>'
                .'<td>'.($i->counted_at === null ? '<span class="pill">no server yet</span>' : ((int) $i->days > 0 ? '<span class="pill ok">+'.(int) $i->days.' days</span>' : '<span class="pill bad">'.$e($i->result).'</span>')).'</td></tr>';
        }

        return $rows === ''
            ? '<p class="muted">Nobody has come through an invite link yet.'.(OrionHosting::on('invite_on') ? '' : ' Invites are switched off (Settings).').'</p>'
            : '<div class="scroll"><table><tr><th>Invited by</th><th>New member</th><th>Joined</th><th>Reward</th></tr>'.$rows.'</table></div>';
    }

    // ------------------------------------------------------------------ sleeping, per server and per plan

    /** The small "Sleep" form in a row of the servers list. */
    public static function sleepForm(object $row, Server $server, array $plans): string
    {
        $plan = $plans[(int) $row->plan_id] ?? null;
        if ($plan !== null && in_array($plan->kind, ['bot', 'vps'], true)) {
            return '';
        }
        $now = $row->sleep === null ? 'plan' : ((int) $row->sleep === 1 ? 'yes' : 'no');
        $planSays = $plan !== null && (bool) ($plan->sleeps ?? false) ? 'sleeps' : 'does not sleep';
        $option = fn (string $value, string $label) => '<option value="'.$value.'"'.($now === $value ? ' selected' : '').'>'.self::e($label).'</option>';

        return OrionHostingAdmin::form('/servers/'.(int) $server->id.'/sleep', '<select name="sleep">'
            .$option('plan', 'When empty: as its plan says ('.$planSays.')').$option('no', 'When empty: never sleeps').$option('yes', 'When empty: sleeps')
            .'</select><button class="btn small">Set</button>', 'inline');
    }

    public static function serverSleep(Request $r, int $id): RedirectResponse
    {
        return OrionHostingAdmin::run(function () use ($r, $id) {
            $server = Server::query()->find($id);
            if ($server === null || ! DB::table(OrionHosting::SERVERS)->where('server_id', $id)->exists()) {
                throw new \InvalidArgumentException('That server is not on a plan (any more).');
            }
            $value = ['yes' => 1, 'no' => 0][(string) $r->input('sleep')] ?? null;
            DB::table(OrionHosting::SERVERS)->where('server_id', $id)->update(['sleep' => $value]);

            return '"'.$server->name.'" '.($value === null ? 'follows its plan again.' : ($value === 1 ? 'sleeps when it is empty'.(OrionHosting::on('sleep_on') ? '.' : ' (once Sleeping is switched on in Settings).') : 'never sleeps.'));
        }, 'servers');
    }

    // ------------------------------------------------------------------ servers made by hand (1.7.1)

    /** The servers that are on no plan: never renewed, never asleep. Each can be put on a plan. */
    public static function handBlock(string $planOptions, $users): string
    {
        $taken = DB::table(OrionHosting::SERVERS)->pluck('server_id')->all();
        $rows = '';
        foreach (Server::query()->whereNotIn('id', $taken)->orderBy('name')->get() as $server) {
            $u = $users[$server->owner_id] ?? null;
            $rows .= '<tr><td><a class="u" href="/admin/servers/'.(int) $server->id.'/edit">'.self::e($server->name).'</a>'
                .($server->isSuspended() ? ' <span class="pill bad">suspended</span>' : '').'<br><small>'.self::e($u->username ?? 'no owner').'</small></td>'
                .'<td><span class="pill">renewing off</span></td>'
                .'<td class="acts">'.OrionHostingAdmin::form('/servers/'.(int) $server->id.'/attach',
                    '<select name="plan">'.$planOptions.'</select>'
                    .'<input type="number" name="days" min="0" max="3650" placeholder="days" style="width:90px" title="Empty or 0 = renewing stays off">'
                    .'<button class="btn small">Put on this plan</button>', 'inline').'</td></tr>';
        }

        return '<h3 style="margin-top:26px">Servers made by hand (not on a plan)</h3>'
            .'<p class="muted small">Made in Admin &rarr; Servers. They never need renewing, are never suspended for it and never sleep. Their owners see them on My servers. "Put on this plan" only records the plan (the server\'s size is not changed). With days filled in, renewing starts from today; empty = renewing stays off. Sleep stays off for it until you change it.</p>'
            .($rows === '' ? '<p class="muted">None.</p>' : '<div class="scroll"><table><tr><th>Server</th><th>Renewing</th><th>Put on a plan</th></tr>'.$rows.'</table></div>');
    }

    public static function attach(Request $r, int $id): RedirectResponse
    {
        return OrionHostingAdmin::run(function () use ($r, $id) {
            $server = Server::query()->find($id);
            if ($server === null) {
                throw new \InvalidArgumentException('That server does not exist any more.');
            }
            if (DB::table(OrionHosting::SERVERS)->where('server_id', $id)->exists()) {
                throw new \InvalidArgumentException('That server is on a plan already.');
            }
            $plan = OrionHosting::plan((int) $r->input('plan'));
            if ($plan === null || $plan->kind === 'vps') {
                throw new \InvalidArgumentException('Pick a plan.');
            }
            $owner = User::query()->find($server->owner_id);
            $days = max(0, min(3650, (int) $r->input('days', 0)));
            $until = $days > 0 ? now()->addDays($days) : null;
            $currency = 'INR';      // the home currency; only shown to the owner
            DB::table(OrionHosting::SERVERS)->insert([
                'server_id' => $server->id,
                'user_id' => $server->owner_id,
                'plan_id' => $plan->id,
                'plan_name' => $plan->name,
                'price' => OrionHosting::priceOf($plan, $currency),
                'currency' => OrionHosting::currencyOf($plan, $currency),
                'paid_until' => $until,
                'warned_at' => null,
                'stage' => 0,
                'suspended_at' => null,
                'sleep' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return '"'.$server->name.'" is on '.$plan->name.' now'.($owner ? ' (owner '.$owner->username.')' : '').'. '
                .($until ? 'It has to be renewed by '.$until->format('j M Y').'.' : 'Renewing is off: it has no end date.').' Sleep is off for it.';
        }, 'servers');
    }

    public static function detachForm(Server $server): string
    {
        return OrionHostingAdmin::form('/servers/'.(int) $server->id.'/detach', '<button class="btn small" onclick="return confirm(\'Take this server off its plan? It then never needs renewing and never sleeps. Its size and files stay as they are.\')">Take off the plan</button>', 'inline');
    }

    public static function detach(Request $r, int $id): RedirectResponse
    {
        return OrionHostingAdmin::run(function () use ($id) {
            $server = Server::query()->find($id);
            if ($server === null || ! DB::table(OrionHosting::SERVERS)->where('server_id', $id)->exists()) {
                throw new \InvalidArgumentException('That server is not on a plan (any more).');
            }
            OrionHosting::setUntil($server, null);      // lifts a suspension that was only there for not renewing
            OrionHostingSleep::forget((int) $server->id);
            DB::table(OrionHosting::SERVERS)->where('server_id', $id)->delete();

            return '"'.$server->name.'" is off its plan: never renewed, never asleep. Its owner still sees it on My servers.';
        }, 'servers');
    }
}
