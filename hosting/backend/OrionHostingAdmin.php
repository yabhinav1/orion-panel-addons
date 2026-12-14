<?php

use App\Models\Egg;
use App\Models\Server;
use App\Models\User;
use App\Services\Servers\SuspensionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Orion Hosting: the owner's page, at /admin/extensions/orion-hosting (admins only; the panel
 * checks that before anything in here runs). One page with everything:
 *
 *   orders waiting   new servers, renewals and upgrades: approve or reject
 *   plans and stock  add stock, change a plan, add or delete plans
 *   servers on plans good until, extend, move to another plan, suspend
 *   give a server    make a server for a member without an order
 *   status notes     lines shown on top of the status page
 *   settings         texts, paying, renewing, which server types are offered, switches
 */
final class OrionHostingAdmin
{
    public const URL = '/admin/extensions/orion-hosting';

    private static function e(mixed $text): string
    {
        return OrionHostingPages::e($text);
    }

    private static function back(string $message, bool $good = true, string $anchor = ''): RedirectResponse
    {
        return redirect(self::URL.($anchor !== '' ? '#'.$anchor : ''))->with('orion-hosting', [$good ? 'ok' : 'bad', $message]);
    }

    /** Runs one action and turns any problem into a red line at the top of the page instead of an error page. */
    public static function run(callable $work, string $anchor = ''): RedirectResponse
    {
        try {
            OrionHosting::ready();

            return self::back((string) $work(), true, $anchor);
        } catch (\Throwable $e) {
            Log::warning('orion-hosting admin: '.$e->getMessage());
            $text = $e instanceof \App\Exceptions\DisplayException || $e instanceof \InvalidArgumentException
                ? $e->getMessage()
                : 'That did not work: '.$e->getMessage();

            return self::back($text, false, $anchor);
        }
    }

    // ------------------------------------------------------------------ plans

    private static function planInput(Request $r): array
    {
        $name = trim((string) $r->input('name'));
        if ($name === '' || mb_strlen($name) > 60) {
            throw new \InvalidArgumentException('A plan needs a name (up to 60 letters).');
        }
        $number = fn (string $key, int $min, int $max): int => max($min, min($max, (int) $r->input($key, 0)));

        return [
            'name' => $name,
            'kind' => in_array($r->input('kind'), ['bot', 'vps'], true) ? (string) $r->input('kind') : 'minecraft',
            'price' => max(0, round((float) $r->input('price', 0), 2)),
            'price_usd' => max(0, round((float) $r->input('price_usd', 0), 2)),
            'cpu' => $number('cpu', 10, 6400),
            'memory' => $number('memory', 128, 262144),
            'disk' => $number('disk', 256, 2097152),
            'ports' => $number('ports', 0, 50),
            'backups' => $number('backups', 0, 100),
            'databases' => $number('databases', 0, 100),
            'stock' => $number('stock', 0, 100000),
            'per_user' => $number('per_user', 0, 1000),
            'visible' => $r->boolean('visible') ? 1 : 0,
            'featured' => $r->boolean('featured') ? 1 : 0,
            'sleeps' => $r->boolean('sleeps') ? 1 : 0,
            'sort' => $number('sort', -1000, 1000),
            'blurb' => mb_substr(trim((string) $r->input('blurb')), 0, 200),
            'custom' => OrionHosting::customCheck((string) $r->input('custom', '')) ?: null,
            'updated_at' => now(),
        ];
    }

    public static function planSave(Request $r, ?int $id = null): RedirectResponse
    {
        return self::run(function () use ($r, $id) {
            $data = self::planInput($r);
            if ($data['custom'] !== null) {
                // "pick your size": the prices shown ("From ...") are those of the smallest size
                $smallest = OrionHosting::sized((object) $data, [$data['memory'], $data['disk'], $data['cpu']], false);
                $data['price'] = $smallest->price;
                $data['price_usd'] = $smallest->price_usd;
            }
            if ($data['price'] > 0 && $data['price_usd'] <= 0) {
                throw new \InvalidArgumentException('A paid plan needs both prices: the one for India and the one in dollars for other countries.');
            }
            if ($data['price'] <= 0) {
                $data['price_usd'] = 0;
            }
            if ($data['kind'] === 'vps') {
                // a free VPS plan can be listed; members see it out of stock until free VPS orders are finished
                $data['ports'] = $data['backups'] = $data['databases'] = 0;
            }
            if ($id === null) {
                DB::table(OrionHosting::PLANS)->insert($data + ['created_at' => now()]);

                return 'Plan "'.$data['name'].'" added.';
            }
            $old = OrionHosting::plan($id);
            if ($old === null) {
                throw new \InvalidArgumentException('That plan does not exist any more.');
            }
            DB::table(OrionHosting::PLANS)->where('id', $id)->update($data);
            OrionHosting::stockChanged($id, (int) $old->stock);

            return 'Plan "'.$data['name'].'" saved.';
        }, 'plans');
    }

    public static function planStock(Request $r, int $id): RedirectResponse
    {
        return self::run(function () use ($r, $id) {
            $plan = OrionHosting::plan($id);
            if ($plan === null) {
                throw new \InvalidArgumentException('That plan does not exist any more.');
            }
            $stock = $r->has('set') ? (int) $r->input('set') : (int) $plan->stock + (int) $r->input('add', 0);
            $stock = max(0, min(100000, $stock));
            DB::table(OrionHosting::PLANS)->where('id', $id)->update(['stock' => $stock, 'updated_at' => now()]);
            $room = $plan->kind === 'vps' || OrionHosting::room((int) $plan->memory, (int) $plan->disk) !== null;
            $told = (int) DB::table(OrionHosting::WAITS)->where('plan_id', $id)->count();
            OrionHosting::stockChanged($id, (int) $plan->stock);
            $told -= (int) DB::table(OrionHosting::WAITS)->where('plan_id', $id)->count();

            return 'Stock of "'.$plan->name.'" is now '.$stock.'.'
                .($stock > 0 && ! $room ? ' Note: no machine has room for this size right now, so it still shows "Out of stock".' : '')
                .($told > 0 ? ' '.$told.' member(s) who asked were mailed that it is back.' : '');
        }, 'plans');
    }

    public static function planDelete(Request $r, int $id): RedirectResponse
    {
        return self::run(function () use ($id) {
            $plan = OrionHosting::plan($id);
            if ($plan === null) {
                throw new \InvalidArgumentException('That plan is already gone.');
            }
            DB::table(OrionHosting::PLANS)->where('id', $id)->delete();
            DB::table(OrionHosting::WAITS)->where('plan_id', $id)->delete();
            $waiting = DB::table(OrionHosting::ORDERS)->where('plan_id', $id)->where('status', 'pending')
                ->update(['status' => 'rejected', 'admin_note' => 'This plan is no longer offered.', 'handled_at' => now(), 'updated_at' => now()]);

            return 'Plan "'.$plan->name.'" deleted. Servers already on it keep running.'.($waiting ? ' '.$waiting.' waiting order(s) were rejected.' : '');
        }, 'plans');
    }

    // ------------------------------------------------------------------ orders

    public static function orderApprove(Request $r, int $id): RedirectResponse
    {
        return self::run(function () use ($r, $id) {
            $note = mb_substr(trim((string) $r->input('admin_note')), 0, 300);

            return OrionHosting::oneAtATime(fn () => self::approveOrder($id, $note));
        }, 'orders');
    }

    /**
     * What "Approve" does: makes, renews or upgrades the server and mails the receipt. Also used when an
     * order is paid online (OrionHostingPay::settle). The caller holds OrionHosting::oneAtATime.
     */
    public static function approveOrder(int $id, string $note): string
    {
        $order = DB::table(OrionHosting::ORDERS)->where('id', $id)->first();
        if ($order === null || $order->status !== 'pending') {
            throw new \InvalidArgumentException('That order was already handled.');
        }
        $user = User::query()->find($order->user_id);
        $plan = OrionHosting::plan((int) $order->plan_id);
        if ($plan !== null && ($spec = OrionHosting::specOf($order)) !== null) {
            $plan = OrionHosting::sized($plan, $spec, false);      // "pick your size": the size the member picked
        }
        if ($user === null) {
            throw new \InvalidArgumentException('The member of this order no longer exists. Reject the order instead.');
        }
        $days = OrionHostingDeals::daysOf($order);      // an order for several months gives several times the days
        if (OrionHostingVps::isOrder($order)) {
            $line = OrionHostingVps::approve($order, $user, $plan, $note);
            if (OrionHostingVps::isFree($order)) {
                try {
                    OrionHostingDeals::count($user, false);      // an invite reward, like a free server; no customer role
                } catch (\Throwable $e) {
                    Log::warning('orion-hosting: invite reward failed: '.$e->getMessage());
                }
            } else {
                OrionHostingDeals::orderDone($order, $user);
            }

            return $line;
        }
        $receipt = fn (string $what, Carbon $until) => array_values(array_filter([
            'Thank you. We got your payment.',
            '**Receipt for order #'.$id.'**  ',
            '**What:** '.$what.'  ',
            '**Plan:** '.$order->plan_name.'  ',
            '**Paid:** '.OrionHosting::money((float) $order->price, (string) $order->currency).str_replace(' · ', ', ', OrionHostingDeals::orderNote($order)).'  ',
            $order->pay_ref !== '' ? '**Payment number:** '.$order->pay_ref.'  ' : null,
            '**Date:** '.now()->format('j M Y, H:i').'  ',
            '**Good until:** '.$until->format('j M Y, H:i'),
            $note !== '' ? 'Note from us: '.$note : null,
            'You get a mail a few days before it runs out. Renew with the Renew button on "My servers" on our website.',
        ]));

        if ($order->type === 'new') {
            if ($plan === null) {
                throw new \InvalidArgumentException('The plan of this order no longer exists. Reject the order instead.');
            }
            $until = now()->addDays($days);
            $server = OrionHosting::makeServer($user, $plan, (int) $order->egg_id, (string) $order->server_name, $until, (string) $order->currency);
            // the member pays what the order said, also when the plan's price changed since
            DB::table(OrionHosting::SERVERS)->where('server_id', $server->id)->update(['price' => $order->price, 'currency' => $order->currency]);
            OrionHosting::takeStock((int) $plan->id);
            $said = 'Server "'.$server->name.'" was made for '.$user->username;
            $what = 'New server "'.$server->name.'"';
        } else {
            $server = Server::query()->find((int) $order->target_server_id);
            $row = $server ? DB::table(OrionHosting::SERVERS)->where('server_id', $server->id)->first() : null;
            if ($server === null || $row === null) {
                throw new \InvalidArgumentException('The server of this order no longer exists. Reject the order instead.');
            }
            if ($order->type === 'upgrade') {
                if ($plan === null) {
                    throw new \InvalidArgumentException('The plan of this order no longer exists. Reject the order instead.');
                }
                if (! OrionHosting::fitsUpgrade($server, $plan)) {
                    throw new \InvalidArgumentException('The machine does not have room to grow "'.$server->name.'" to '.$plan->name.' right now.');
                }
                OrionHosting::applyPlan($server, $plan, (string) $order->currency);
                DB::table(OrionHosting::SERVERS)->where('server_id', $server->id)->update(['price' => $order->price, 'currency' => $order->currency]);
                $until = now()->addDays($days);
                $said = '"'.$server->name.'" was moved to '.$plan->name;
                $what = 'Upgrade of "'.$server->name.'" to '.$plan->name.' (the new size counts from its next restart)';
            } else {
                $from = $row->paid_until !== null && Carbon::parse($row->paid_until)->isFuture() ? Carbon::parse($row->paid_until) : now();
                $until = $from->copy()->addDays($days);
                $said = '"'.$server->name.'" was renewed';
                $what = 'Renewal of "'.$server->name.'"';
            }
            OrionHosting::setUntil($server, $until);
        }
        DB::table(OrionHosting::ORDERS)->where('id', $id)->update([
            'status' => 'done', 'server_id' => $server->id, 'handled_at' => now(), 'updated_at' => now(), 'admin_note' => $note,
        ]);
        OrionHosting::mail($user, 'Receipt for order #'.$id, $receipt($what, $until), 'Open my server', url('/server/'.$server->uuidShort));
        OrionHostingShare::tellOwnerOfServer($server, $user, $what.', good until '.$until->format('j M Y').'.');
        OrionHostingDeals::orderDone($order, $user);      // the invite reward and the Discord role

        return 'Order #'.$id.' approved. '.$said.', good until '.$until->format('j M Y').'. The member got a receipt by mail.';
    }

    public static function orderReject(Request $r, int $id): RedirectResponse
    {
        return self::run(function () use ($r, $id) {
            $order = DB::table(OrionHosting::ORDERS)->where('id', $id)->where('status', 'pending')->first();
            if ($order === null) {
                throw new \InvalidArgumentException('That order was already handled.');
            }
            $note = mb_substr(trim((string) $r->input('admin_note')), 0, 300);
            DB::table(OrionHosting::ORDERS)->where('id', $id)->update(['status' => 'rejected', 'handled_at' => now(), 'updated_at' => now(), 'admin_note' => $note]);
            if (($user = User::query()->find($order->user_id)) !== null) {
                $freeAsk = (float) $order->price <= 0;
                OrionHosting::mail($user, $freeAsk ? 'Your free VPS request was not accepted' : 'Order #'.$id.' was not accepted', array_values(array_filter([
                    $freeAsk
                        ? 'Your request for a free VPS ("'.$order->server_name.'") was not accepted this time.'
                        : 'Your order #'.$id.' ('.$order->plan_name.', '.OrionHosting::money((float) $order->price, (string) $order->currency).') was not accepted.',
                    $note !== '' ? '**Reason:** '.$note : null,
                    $freeAsk ? 'You are welcome to ask again later, or ask us in Discord.' : 'If you already paid, tell us in Discord with your payment number and we sort it out.',
                ])), 'Open my orders', url('/my-servers'));
            }

            return 'Order #'.$id.' rejected. The member got a mail.';
        }, 'orders');
    }

    public static function give(Request $r): RedirectResponse
    {
        return self::run(function () use ($r) {
            $user = User::query()->find((int) $r->input('user'));
            $plan = OrionHosting::plan((int) $r->input('plan'));
            $name = trim((string) $r->input('name'));
            $egg = (int) $r->input('type');
            if ($user === null || $plan === null) {
                throw new \InvalidArgumentException('Pick a member and a plan.');
            }
            if (mb_strlen($name) < 3 || mb_strlen($name) > 40) {
                throw new \InvalidArgumentException('Give the server a name of 3 to 40 letters.');
            }
            if (! Egg::query()->where('id', $egg)->exists()) {
                throw new \InvalidArgumentException('Pick a server type.');
            }
            $days = (int) $r->input('days', 0);
            $until = $days > 0 ? now()->addDays(min($days, 3650)) : null;

            $currency = $r->input('currency') === 'USD' ? 'USD' : 'INR';

            return OrionHosting::oneAtATime(function () use ($user, $plan, $egg, $name, $until, $r, $currency) {
                $server = OrionHosting::makeServer($user, $plan, $egg, $name, $until, $currency);
                if ($r->boolean('take_stock')) {
                    OrionHosting::takeStock((int) $plan->id);
                }

                return 'Server "'.$server->name.'" ('.$plan->name.') was made for '.$user->username.'.'
                    .($until ? ' Good until '.$until->format('j M Y').'; after that it has to be renewed like any other.' : ' It has no end date and never needs renewing.');
            });
        }, 'give');
    }

    // ------------------------------------------------------------------ servers

    private static function tracked(int $serverId): array
    {
        $row = DB::table(OrionHosting::SERVERS)->where('server_id', $serverId)->first();
        $server = Server::query()->find($serverId);
        if ($row === null || $server === null) {
            throw new \InvalidArgumentException('That server is not on a plan (any more).');
        }

        return [$row, $server];
    }

    public static function serverPaid(Request $r, int $id): RedirectResponse
    {
        return self::run(function () use ($r, $id) {
            [$row, $server] = self::tracked($id);
            if ($r->has('clear')) {
                $until = null;
            } elseif ((int) $r->input('days', 0) > 0) {
                $from = $row->paid_until !== null && Carbon::parse($row->paid_until)->isFuture() ? Carbon::parse($row->paid_until) : now();
                $until = $from->copy()->addDays(min((int) $r->input('days'), 3650));
            } else {
                try {
                    $until = Carbon::parse((string) $r->input('until'))->endOfDay();
                } catch (\Throwable) {
                    throw new \InvalidArgumentException('Fill in a date.');
                }
            }
            OrionHosting::setUntil($server, $until);

            return $until === null
                ? '"'.$server->name.'" has no end date any more and never needs renewing.'
                : '"'.$server->name.'" is good until '.$until->format('j M Y').'.';
        }, 'servers');
    }

    public static function serverSuspend(Request $r, int $id, bool $suspend): RedirectResponse
    {
        return self::run(function () use ($id, $suspend) {
            [$row, $server] = self::tracked($id);
            app(SuspensionService::class)->toggle($server, $suspend ? 'suspend' : 'unsuspend');
            if (! $suspend && (int) $row->stage === 2) {
                // It was suspended for not being renewed. Without a new date it would be suspended again at the next check.
                DB::table(OrionHosting::SERVERS)->where('server_id', $id)->update(['stage' => 0, 'suspended_at' => null]);

                return '"'.$server->name.'" is no longer suspended. Its time has still run out: give it more days below, or it is suspended again within 15 minutes.';
            }

            return '"'.$server->name.'" is '.($suspend ? 'suspended: it is stopped and its owner cannot start it.' : 'no longer suspended.');
        }, 'servers');
    }

    /** Moves a server to another plan: the new sizes are applied, files and world stay. */
    public static function serverPlan(Request $r, int $id): RedirectResponse
    {
        return self::run(function () use ($r, $id) {
            [$row, $server] = self::tracked($id);
            $plan = OrionHosting::plan((int) $r->input('plan'));
            if ($plan === null) {
                throw new \InvalidArgumentException('Pick a plan.');
            }
            if (! OrionHosting::fitsUpgrade($server, $plan)) {
                throw new \InvalidArgumentException('The machine this server is on does not have room for '.$plan->name.' right now.');
            }
            OrionHosting::applyPlan($server, $plan, (string) $row->currency);

            return '"'.$server->name.'" is now on '.$plan->name.'. The new size counts from its next restart.';
        }, 'servers');
    }

    // ------------------------------------------------------------------ status notes

    public static function noteAdd(Request $r): RedirectResponse
    {
        return self::run(function () use ($r) {
            $title = mb_substr(trim((string) $r->input('title')), 0, 120);
            if ($title === '') {
                throw new \InvalidArgumentException('A note needs a headline.');
            }
            DB::table(OrionHosting::NOTES)->insert([
                'kind' => in_array($r->input('kind'), ['info', 'maintenance', 'problem'], true) ? $r->input('kind') : 'info',
                'title' => $title,
                'body' => mb_substr(trim((string) $r->input('body')), 0, 1500),
                'created_at' => now(),
            ]);

            return 'The note is on the status page and on top of the home page now.';
        }, 'notes');
    }

    public static function noteEnd(Request $r, int $id, bool $delete): RedirectResponse
    {
        return self::run(function () use ($id, $delete) {
            if ($delete) {
                DB::table(OrionHosting::NOTES)->where('id', $id)->delete();

                return 'Note deleted.';
            }
            DB::table(OrionHosting::NOTES)->where('id', $id)->whereNull('ended_at')->update(['ended_at' => now()]);

            return 'Note marked as over. It stays under "Earlier" on the status page for a week.';
        }, 'notes');
    }

    // ------------------------------------------------------------------ VPS (machines made by hand)

    public static function vps(Request $r, int $id, string $what): RedirectResponse
    {
        return self::run(fn () => match ($what) {
            'save' => OrionHostingVps::save($r, $id),
            'paid' => OrionHostingVps::paid($r, $id),
            'remake' => self::remake($id),
            default => OrionHostingVps::remove($id),
        }, 'vps');
    }

    /** "Make it again": a free VPS whose making at Oracle failed. */
    private static function remake(int $id): string
    {
        $row = DB::table(OrionHostingVps::TABLE)->where('id', $id)->first();
        if ($row === null || (int) ($row->cloud ?? 0) !== 1) {
            throw new \InvalidArgumentException('That VPS is not one made at Oracle.');
        }
        if (trim((string) $row->address) !== '' || (int) $row->stage === 3) {
            throw new \InvalidArgumentException('"'.$row->name.'" is already made (or being deleted).');
        }
        if (OrionHostingCloud::busy($id, 'make')) {
            throw new \InvalidArgumentException('"'.$row->name.'" is being made already. Give it a few minutes.');
        }
        OrionHostingCloud::queue($id, 'make');

        return '"'.$row->name.'" is being made at Oracle again. You get a Discord line when it is done or fails.';
    }

    // ------------------------------------------------------------------ settings

    public static function settingsSave(Request $r): RedirectResponse
    {
        return self::run(function () use ($r) {
            $values = [];
            foreach (['currency', 'hero_title', 'hero_text', 'location', 'discord_url', 'pay_text', 'pay_text_intl', 'home_country', 'upi_id', 'upi_name', 'minecraft_types', 'bot_types',
                'reserved_ports', 'free_days', 'paid_days', 'renew_window', 'delete_days', 'announce_webhook', 'rules_text', 'refund_text', 'vps_os', 'privacy_text', 'contact_email'] as $key) {
                if ($r->has($key)) {
                    $values[$key] = mb_substr(trim((string) $r->input($key)), 0, 3000);
                }
            }
            if (isset($values['home_country'])) {
                $values['home_country'] = strtoupper($values['home_country']);
                if (! preg_match('/^[A-Z]{2}$/', $values['home_country'])) {
                    throw new \InvalidArgumentException('The home country is two letters, for example IN.');
                }
            }
            // The list of ways to pay: one row each; a row with no name is dropped.
            if (is_array($r->input('pm'))) {
                $methods = [];
                foreach ($r->input('pm') as $row) {
                    $name = mb_substr(trim((string) ($row['name'] ?? '')), 0, 40);
                    if ($name === '' || count($methods) >= 12) {
                        continue;
                    }
                    $methods[] = [
                        'name' => $name,
                        'who' => in_array($row['who'] ?? '', ['home', 'world'], true) ? $row['who'] : 'all',
                        'details' => mb_substr(trim((string) ($row['details'] ?? '')), 0, 300),
                        'qr' => ! empty($row['qr']),
                    ];
                }
                $values['pay_methods'] = json_encode($methods, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            foreach (['home_on_root', 'orders_open', 'expire_on', 'return_stock', 'free_needs_discord', 'free_needs_google', 'pay_razorpay', 'pay_crypto'] as $key) {
                $values[$key] = $r->boolean($key) ? '1' : '0';
            }
            foreach (['discord_url', 'announce_webhook'] as $key) {
                if (($values[$key] ?? '') !== '' && ! str_starts_with($values[$key], 'https://')) {
                    throw new \InvalidArgumentException('Links have to start with https://');
                }
            }
            if (($values['currency'] ?? 'x') === '' || ($values['hero_title'] ?? 'x') === '') {
                throw new \InvalidArgumentException('The currency sign and the headline cannot be empty.');
            }
            if (($values['contact_email'] ?? '') !== '' && ! filter_var($values['contact_email'], FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('That does not look like an email address.');
            }
            if (($values['upi_id'] ?? '') !== '' && ! preg_match('/^[A-Za-z0-9._-]{2,}@[A-Za-z0-9.-]{2,}$/', $values['upi_id'])) {
                throw new \InvalidArgumentException('That does not look like a UPI ID. It looks like name@bank.');
            }
            foreach (['minecraft_types', 'bot_types'] as $key) {
                if (isset($values[$key])) {
                    $values[$key] = implode(',', array_values(array_filter(array_map('intval', preg_split('/[\s,]+/', $values[$key]) ?: []))));
                }
            }
            foreach (['free_days' => [1, 365], 'paid_days' => [1, 366], 'renew_window' => [1, 30], 'delete_days' => [0, 60]] as $key => [$min, $max]) {
                if (isset($values[$key])) {
                    $values[$key] = (string) max($min, min($max, (int) $values[$key]));
                }
            }
            $values = OrionHostingAdminMore::settings($r, $values);      // the settings added in version 1.7
            OrionHosting::saveSettings($values);

            return 'Settings saved.';
        }, 'settings');
    }

    // ------------------------------------------------------------------ the page

    public static function form(string $path, string $inner, string $class = ''): string
    {
        return '<form method="post" action="'.self::URL.$path.'" class="'.$class.'"><input type="hidden" name="_token" value="'.self::e(csrf_token()).'">'.$inner.'</form>';
    }

    public static function field(string $label, string $name, mixed $value, string $type = 'text', string $more = ''): string
    {
        return '<label class="f"><span>'.self::e($label).'</span><input type="'.$type.'" name="'.$name.'" value="'.self::e($value).'" '.$more.'></label>';
    }

    public static function area(string $label, string $name, mixed $value, int $rows = 3, int $max = 800): string
    {
        return '<label class="f"><span>'.self::e($label).'</span><textarea name="'.$name.'" rows="'.$rows.'" maxlength="'.$max.'">'.self::e($value).'</textarea></label>';
    }

    public static function tick(string $label, string $name, bool $on): string
    {
        return '<label class="tick"><input type="checkbox" name="'.$name.'" value="1"'.($on ? ' checked' : '').'> '.self::e($label).'</label>';
    }

    private static function planFields(?object $p): string
    {
        $v = fn (string $key, mixed $default) => $p->{$key} ?? $default;
        $kind = (string) $v('kind', 'minecraft');

        return '<div class="fields">'
            .self::field('Name', 'name', $v('name', ''), 'text', 'required maxlength="60"')
            .'<label class="f"><span>For</span><select name="kind"><option value="minecraft"'.($kind === 'minecraft' ? ' selected' : '').'>Minecraft servers</option><option value="bot"'.($kind === 'bot' ? ' selected' : '').'>Bots and apps</option><option value="vps"'.($kind === 'vps' ? ' selected' : '').'>VPS (a machine you make by hand)</option></select></label>'
            .self::field('Price per month in India, '.OrionHosting::setting('currency').' (0 = free)', 'price', rtrim(rtrim(number_format((float) $v('price', 0), 2, '.', ''), '0'), '.'), 'number', 'min="0" step="0.01"')
            .self::field('Price per month in other countries, $', 'price_usd', number_format((float) $v('price_usd', 0), 2, '.', ''), 'number', 'min="0" step="0.01"')
            .self::field('Stock (servers left)', 'stock', $v('stock', 0), 'number', 'min="0"')
            .self::field('Memory (MB)', 'memory', $v('memory', 2048), 'number', 'min="128" step="128"')
            .self::field('CPU (100 = one core; servers get 1.5 times this, and members are shown that)', 'cpu', $v('cpu', 100), 'number', 'min="10" step="10"')
            .self::field('Storage (MB)', 'disk', $v('disk', 5120), 'number', 'min="256" step="256"')
            .self::field('Extra ports', 'ports', $v('ports', 1), 'number', 'min="0"')
            .self::field('Backups', 'backups', $v('backups', 1), 'number', 'min="0"')
            .self::field('Databases', 'databases', $v('databases', 0), 'number', 'min="0"')
            .self::field('Most one member can have (0 = no limit)', 'per_user', $v('per_user', 0), 'number', 'min="0"')
            .self::field('Order on the page (low first)', 'sort', $v('sort', 100), 'number')
            .'</div>'
            .self::field('One line under the name', 'blurb', $v('blurb', ''), 'text', 'maxlength="200"')
            .self::area('Pick your size (empty = a normal plan). Memory, storage and CPU above are the smallest size; here: biggest ("max", MB, MB, %), slider steps, and prices per GB of memory, per GB of storage, per extra 100% CPU, a base and a lowest price, for India ("inr") and other countries ("usd"). Prices above are then worked out by themselves.', 'custom', (string) $v('custom', ''), 3, 1000)
            .'<div class="row">'.self::tick('Shown on the pages', 'visible', (bool) $v('visible', true)).self::tick('Marked "Recommended"', 'featured', (bool) $v('featured', false))
            .self::tick('Servers on this plan sleep when empty (Minecraft only; needs Settings -> Sleeping switched on)', 'sleeps', (bool) $v('sleeps', false)).'</div>';
    }

    public static function page(Request $request): Response
    {
        OrionHosting::ready();
        $e = [self::class, 'e'];
        $l = OrionHostingPages::look();
        $s = OrionHosting::settings();
        $machines = OrionHosting::machines();
        $plans = OrionHosting::plans(true);
        $planNames = [];
        foreach ($plans as $p) {
            $planNames[(int) $p->id] = $p;
        }

        // ---- the line at the top after an action
        $flash = $request->hasSession() ? $request->session()->get('orion-hosting') : null;
        $notice = is_array($flash) ? '<div class="note '.($flash[0] === 'ok' ? 'ok' : 'bad').'">'.$e($flash[1] ?? '').'</div>' : '';

        // ---- machines
        $machineCards = '';
        foreach ($machines as $m) {
            $live = OrionHosting::live($m['node']);
            $machineCards .= '<div class="card"><h3>'.$e($m['name']).' <span class="pill '.($live['ok'] ? 'ok' : 'bad').'">'.($live['ok'] ? 'answering' : 'not answering').'</span>'.($m['open'] ? '' : ' <span class="pill bad">closed for new servers</span>').'</h3>'
                .'<p>'.$m['servers'].' servers &middot; memory promised '.$e(OrionHosting::size($m['memory_used'])).' of '.$e(OrionHosting::size($m['memory_total'])).' (<b>'.$e(OrionHosting::size($m['memory_free'])).' free</b>)'
                .' &middot; storage '.$e(OrionHosting::size($m['disk_used'])).' of '.$e(OrionHosting::size($m['disk_total'])).' &middot; '.$m['ports_free'].' free ports</p>'.OrionHostingCare::machineGraph($m['node']).'</div>';
        }

        // ---- orders waiting
        $pending = DB::table(OrionHosting::ORDERS)->where('status', 'pending')->orderBy('id')->get();
        $users = User::query()->orderBy('username')->get(['id', 'username', 'email'])->keyBy('id');
        $eggs = Egg::query()->orderBy('nest_id')->orderBy('name')->get(['id', 'name', 'nest_id'])->keyBy('id');
        $orderRows = '';
        foreach ($pending as $o) {
            $u = $users[$o->user_id] ?? null;
            $plan = $planNames[(int) $o->plan_id] ?? null;
            $target = $o->target_server_id ? Server::query()->find((int) $o->target_server_id) : null;
            if (OrionHostingVps::isOrder($o)) {
                $fits = $o->type === 'new' ? $plan !== null : DB::table(OrionHostingVps::TABLE)->where('id', (int) $o->vps_id)->exists();
                $wants = $o->type === 'new'
                    ? 'New VPS "'.$e($o->server_name).'" &middot; '.$e($o->os).' &middot; you make the machine by hand after approving'
                    : 'Renew the VPS "'.$e($o->server_name).'" for '.(int) $s['paid_days'].' days';
                $button = $o->type === 'new' ? 'Paid: I will make it' : 'Paid: renew it';
                if (OrionHostingVps::isFree($o)) {
                    $wants = '<span class="pill">FREE VPS REQUEST</span> "'.$e($o->server_name).'" &middot; '.$e($o->os).' &middot; read why below; if you approve, you set the machine up by hand';
                    $button = OrionHostingCloud::makesFree() ? 'Approve: made at Oracle by itself' : 'Approve: I will set it up';
                }
            } elseif ($o->type === 'new') {
                $fits = $plan !== null && OrionHosting::room((int) $plan->memory, (int) $plan->disk, $machines) !== null;
                $wants = 'New server "'.$e($o->server_name).'" &middot; '.$e($eggs[$o->egg_id]->name ?? 'type gone');
                $button = 'Paid: make the server';
            } elseif ($o->type === 'upgrade') {
                $fits = $plan !== null && $target !== null && OrionHosting::fitsUpgrade($target, $plan, $machines);
                $wants = 'Upgrade "'.$e($o->server_name).'" to this plan';
                $button = 'Paid: upgrade it';
            } else {
                $fits = $target !== null;
                $wants = 'Renew "'.$e($o->server_name).'" for '.OrionHostingDeals::daysOf($o).' days';
                $button = 'Paid: renew it';
            }
            $orderRows .= '<tr><td>#'.(int) $o->id.'<br><small>'.$e(Carbon::parse($o->created_at)->diffForHumans()).'</small></td>'
                .'<td>'.$e($u->username ?? 'deleted member').'<br><small>'.$e($u->email ?? '').($o->country !== '' ? '<br>ordered from: '.$e($o->country) : '').'</small></td>'
                .'<td><b>'.$e($o->plan_name).'</b> &middot; <b>'.$e(OrionHosting::money((float) $o->price, (string) $o->currency)).'</b>'.$e(OrionHostingDeals::orderNote($o)).'<br><small>'.$wants.'</small>'
                .((float) $o->price <= 0 ? '' : ($o->pay_ref !== '' ? '<br><span class="pill ok">says paid</span> <small>payment number: <b>'.$e($o->pay_ref).'</b></small>' : '<br><small>no payment number typed in yet</small>'))
                .($o->note !== '' ? '<br><small>'.((float) $o->price <= 0 ? '<b>What it is for:</b> ' : 'Member wrote: ').$e($o->note).'</small>' : '')
                .($fits ? '' : '<br><small class="badtext">'.(OrionHostingVps::isOrder($o) ? 'The plan or the VPS of this order no longer exists.' : ($o->type === 'renew' ? 'The server no longer exists.' : 'No room for this on the machine right now.')).'</small>').'</td>'
                .'<td class="acts">'
                .self::form('/orders/'.(int) $o->id.'/approve', '<input type="text" name="admin_note" placeholder="Note for the member (optional)" maxlength="300"><button class="btn main small"'.($fits ? '' : ' disabled').'>'.$button.'</button>', 'inline')
                .self::form('/orders/'.(int) $o->id.'/reject', '<input type="text" name="admin_note" placeholder="Why (the member sees this)" maxlength="300"><button class="btn red small">Reject</button>', 'inline')
                .'</td></tr>';
        }
        $ordersBlock = $orderRows === ''
            ? '<p class="muted">No orders are waiting.</p>'
            : '<div class="scroll"><table><tr><th>Order</th><th>Member</th><th>Wants</th><th>What to do</th></tr>'.$orderRows.'</table></div>';

        // ---- plans and stock
        $waits = DB::table(OrionHosting::WAITS)->selectRaw('plan_id, COUNT(*) as n')->groupBy('plan_id')->pluck('n', 'plan_id');
        $planBlocks = '';
        foreach ($plans as $p) {
            $free = (float) $p->price <= 0;
            [$ok, $label] = OrionHosting::availability($p, null, $machines);
            $on = $p->kind === 'vps' ? OrionHostingVps::count((int) $p->id) : (int) DB::table(OrionHosting::SERVERS)->where('plan_id', $p->id)->count();
            $asked = (int) ($waits[$p->id] ?? 0);
            $stockButtons = self::form('/plans/'.(int) $p->id.'/stock', '<button class="btn small" name="add" value="1">+1</button><button class="btn small" name="add" value="5">+5</button><button class="btn small" name="add" value="-1">-1</button><button class="btn small" name="set" value="0">Set to 0</button>', 'inline');
            $planBlocks .= '<div class="planrow"><div class="head">'
                .'<div class="what"><b>'.$e($p->name).'</b> <span class="pill">'.($p->kind === 'bot' ? 'Bots' : ($p->kind === 'vps' ? 'VPS' : 'Minecraft')).'</span>'.($p->visible ? '' : ' <span class="pill bad">hidden</span>').(($p->sleeps ?? false) && ! in_array($p->kind, ['bot', 'vps'], true) ? ' <span class="pill">sleeps when empty</span>' : '')
                .(($c = OrionHosting::customOf($p)) !== null ? ' <span class="pill">pick your size: up to '.$e(OrionHosting::size((int) $c['max'][0])).', '.$e(OrionHosting::size((int) $c['max'][1])).', '.OrionHosting::cpuShown((object) ['cpu' => (int) $c['max'][2]]).'% CPU</span>' : '')
                .'<br><small>'.($c !== null ? 'from ' : '').$e(OrionHosting::bothPrices($p)).($free ? ', renewed every '.(int) $s['free_days'].' days' : ' / month').' &middot; '.$e(OrionHosting::size((int) $p->memory)).' memory &middot; '.($p->kind === 'vps' ? $e(OrionHostingVps::cores($p)) : OrionHosting::cpuShown($p).'% CPU (set: '.(int) $p->cpu.')').' &middot; '.$e(OrionHosting::size((int) $p->disk)).' storage &middot; '.$on.' servers on it'
                .($asked > 0 ? ' &middot; <b>'.$asked.' asked to be told when it is back</b>' : '').'</small></div>'
                .'<div class="stock"><span class="num">'.(int) $p->stock.'</span><small>in stock</small><span class="pill '.($ok ? 'ok' : 'bad').'">members see: '.$e($label).'</span></div>'
                .'<div class="acts">'.$stockButtons.'</div></div>'
                .'<details><summary>Change this plan</summary>'
                .self::form('/plans/'.(int) $p->id, self::planFields($p).'<div class="row"><button class="btn main small">Save plan</button></div>')
                .self::form('/plans/'.(int) $p->id.'/delete', '<button class="btn red small" onclick="return confirm(\'Delete this plan? Servers already on it keep running.\')">Delete plan</button>', 'inline')
                .'</details></div>';
        }
        $addPlan = '<details class="add"><summary>+ Add a plan</summary>'.self::form('/plans', self::planFields(null).'<div class="row"><button class="btn main small">Add plan</button></div>').'</details>';

        // ---- servers on plans
        $planOptions = '';
        foreach ($plans as $p) {
            if ($p->kind === 'vps') {
                continue;      // a VPS is not a server on our machines
            }
            $planOptions .= '<option value="'.(int) $p->id.'">'.$e($p->name.' ('.OrionHosting::bothPrices($p).', '.OrionHosting::size((int) $p->memory).')').'</option>';
        }
        $serverRows = '';
        foreach (DB::table(OrionHosting::SERVERS)->orderByRaw('paid_until IS NULL, paid_until')->get() as $row) {
            $server = Server::query()->find($row->server_id);
            if ($server === null) {
                continue;
            }
            $u = $users[$row->user_id] ?? null;
            $until = $row->paid_until ? Carbon::parse($row->paid_until) : null;
            $free = (float) $row->price <= 0;
            $step = $free ? (int) $s['free_days'] : (int) $s['paid_days'];
            if ($until === null) {
                $paid = '<span class="pill">renewing off</span><br><small>no end date</small>';
            } elseif ((int) $row->stage === 2) {
                $gone = Carbon::parse($row->suspended_at ?? $row->paid_until)->addDays(OrionHosting::days('delete_days', 0));
                $paid = '<span class="badtext"><b>not renewed</b></span><br><small>'.($free ? 'deleted '.$e($gone->format('j M, H:i')) : 'paid: kept, stays suspended').'</small>';
            } elseif ($until->isPast()) {
                $paid = '<span class="badtext"><b>ended '.$e($until->format('j M Y')).'</b></span>';
            } else {
                $paid = $e($until->format('j M Y')).'<br><small>'.$e($until->diffForHumans()).'</small>';
            }
            $suspended = $server->isSuspended();
            $serverRows .= '<tr><td><a class="u" href="/admin/servers/'.(int) $server->id.'/edit">'.$e($server->name).'</a>'.($suspended ? ' <span class="pill bad">suspended</span>' : '').(DB::table(OrionHostingSleep::TABLE)->where('server_id', $server->id)->whereNotNull('asleep_at')->exists() ? ' <span class="pill">asleep</span>' : '').'<br><small>'.$e($u->username ?? 'deleted member').'</small></td>'
                .'<td>'.$e($row->plan_name).'<br><small>'.$e(OrionHosting::money((float) $row->price, (string) $row->currency)).'</small></td>'
                .'<td>'.$paid.'</td>'
                .'<td class="acts">'
                .self::form('/servers/'.(int) $server->id.'/paid', '<button class="btn small" name="days" value="'.$step.'">+'.$step.' days</button><input type="date" name="until"><button class="btn small">Set date</button><button class="btn small" name="clear" value="1">Renewing off</button>', 'inline')
                .self::form('/servers/'.(int) $server->id.'/plan', '<select name="plan">'.$planOptions.'</select><button class="btn small">Move to plan</button>', 'inline')
                .self::form('/servers/'.(int) $server->id.($suspended ? '/unsuspend' : '/suspend'), '<button class="btn small'.($suspended ? '' : ' red').'">'.($suspended ? 'Unsuspend' : 'Suspend').'</button>', 'inline')
                .OrionHostingAdminMore::sleepForm($row, $server, $planNames)
                .OrionHostingAdminMore::detachForm($server)
                .'</td></tr>';
        }
        $handBlock = OrionHostingAdminMore::handBlock($planOptions, $users);
        $serversBlock = $serverRows === ''
            ? '<p class="muted">No server is on a plan yet.</p>'
            : '<div class="scroll"><table><tr><th>Server</th><th>Plan</th><th>Good until</th><th>What to do</th></tr>'.$serverRows.'</table></div>';

        // ---- VPS: machines made by hand
        $vpsRows = '';
        foreach (DB::table(OrionHostingVps::TABLE)->orderByRaw("address = '' DESC")->orderByRaw('paid_until IS NULL, paid_until')->get() as $v) {
            $u = $users[$v->user_id] ?? null;
            $vp = $planNames[(int) $v->plan_id] ?? null;
            $ready = trim((string) $v->address) !== '';
            $until = $v->paid_until ? Carbon::parse($v->paid_until) : null;
            $cloud = (int) ($v->cloud ?? 0) === 1;
            $cloudLine = $cloud ? '<br><span class="pill">made at Oracle</span>'.($v->cloud_note !== '' ? '<br><small>'.$e($v->cloud_note).'</small>' : '') : '';
            if ((int) $v->stage === 3) {
                $when = '<span class="badtext"><b>being deleted</b></span>';
            } elseif (! $ready && $cloud) {
                $when = '<span class="pill">being made</span><br><small>days start when it is ready</small>';
            } elseif (! $ready) {
                $when = '<span class="pill bad">make it now</span><br><small>days start when you save the login</small>';
            } elseif ($until === null) {
                $when = '<span class="muted">no end date</span>';
            } elseif ((int) $v->stage === 2 || $until->isPast()) {
                $when = '<span class="badtext"><b>ended '.$e($until->format('j M Y')).'</b></span><br><small>switch it off; delete after '.OrionHostingVps::KEEP_DAYS.' days</small>';
            } else {
                $when = $e($until->format('j M Y')).'<br><small>'.$e($until->diffForHumans()).'</small>';
            }
            $vpsRows .= '<tr><td><b>'.$e($v->name).'</b><br><small>'.$e($u->username ?? 'deleted member').'<br>'.$e($u->email ?? '').'</small></td>'
                .'<td>'.$e($v->plan_name).' &middot; '.$e(OrionHosting::money((float) $v->price, (string) $v->currency)).'<br><small>'.$e($v->os)
                .($vp ? '<br>'.$e(OrionHostingVps::cores($vp).', '.OrionHosting::size((int) $vp->memory).' memory, '.OrionHosting::size((int) $vp->disk).' disk') : '').'</small></td>'
                .'<td>'.$when.$cloudLine.'</td>'
                .'<td class="acts">'
                .($cloud && ! $ready && (int) $v->stage !== 3 && ! OrionHostingCloud::busy((int) $v->id, 'make')
                    ? self::form('/vps/'.(int) $v->id.'/remake', '<button class="btn main small">Make it again at Oracle</button>', 'inline') : '')
                .self::form('/vps/'.(int) $v->id.'/save', '<input type="text" name="address" value="'.$e($v->address).'" placeholder="Address (IP)" maxlength="120" required>'
                    .'<input type="text" name="login" value="'.$e($v->login).'" placeholder="Login name" maxlength="60" style="width:110px" required>'
                    .'<input type="text" name="password" value="" placeholder="'.($ready ? 'Password (empty = unchanged)' : 'Password').'" maxlength="200" autocomplete="off"'.($ready ? '' : ' required').'>'
                    .'<input type="text" name="info" value="'.$e($v->info).'" placeholder="Note for the member (optional)" maxlength="300">'
                    .($ready ? self::tick('mail the member', 'tell', false) : '')
                    .'<button class="btn main small">'.($ready ? 'Save' : 'Save: it is ready').'</button>', 'inline')
                .self::form('/vps/'.(int) $v->id.'/paid', '<button class="btn small" name="days" value="'.(int) $s['paid_days'].'">+'.(int) $s['paid_days'].' days</button><input type="date" name="until"><button class="btn small">Set date</button>', 'inline')
                .((int) $v->stage === 3 ? '' : ($cloud
                    ? self::form('/vps/'.(int) $v->id.'/remove', '<button class="btn red small" onclick="return confirm(\'Delete this VPS? The machine and its disk are deleted at Oracle, with all its files. The member is not mailed.\')">Delete it</button>', 'inline')
                    : self::form('/vps/'.(int) $v->id.'/remove', '<button class="btn red small" onclick="return confirm(\'Take this VPS off the list? The machine itself is not touched: delete it where you made it.\')">Remove from the list</button>', 'inline')))
                .'</td></tr>';
        }
        $vpsBlock = $vpsRows === ''
            ? '<p class="muted">No VPS yet. Add a plan with "For: VPS" under Plans and give it stock; orders for it then wait above like any other order.</p>'
            : '<div class="scroll"><table><tr><th>VPS</th><th>Plan</th><th>Good until</th><th>Login details and what to do</th></tr>'.$vpsRows.'</table></div>';

        // ---- give a server
        $userOptions = '';
        foreach ($users as $u) {
            $userOptions .= '<option value="'.(int) $u->id.'">'.$e($u->username.' ('.$u->email.')').'</option>';
        }
        $typeOptions = '';
        foreach (OrionHosting::types('minecraft') + OrionHosting::types('bot') as $id => $name) {
            $typeOptions .= '<option value="'.(int) $id.'">'.$e($name).'</option>';
        }
        $giveBlock = self::form('/give', '<div class="fields">'
            .'<label class="f"><span>Member</span><select name="user">'.$userOptions.'</select></label>'
            .'<label class="f"><span>Plan</span><select name="plan">'.$planOptions.'</select></label>'
            .'<label class="f"><span>Server type</span><select name="type">'.$typeOptions.'</select></label>'
            .self::field('Server name', 'name', '', 'text', 'required minlength="3" maxlength="40"')
            .self::field('Good for how many days (0 = no end date)', 'days', 0, 'number', 'min="0"')
            .'<label class="f"><span>If it is a paid plan, the member renews in</span><select name="currency"><option value="INR">'.$e($s['currency']).' (India)</option><option value="USD">$ (other countries)</option></select></label>'
            .'</div><div class="row">'.self::tick('Take one from the plan\'s stock', 'take_stock', false).'<button class="btn main small">Make the server</button></div>');

        // ---- past orders
        $pastRows = '';
        $typeWords = ['new' => 'new server', 'renew' => 'renewal', 'upgrade' => 'upgrade'];
        foreach (DB::table(OrionHosting::ORDERS)->where('status', '!=', 'pending')->orderByDesc('id')->limit(25)->get() as $o) {
            $u = $users[$o->user_id] ?? null;
            $pastRows .= '<tr><td>#'.(int) $o->id.'</td><td>'.$e($u->username ?? 'deleted member').'</td><td>'.$e($o->plan_name).' &middot; '.$e(OrionHosting::money((float) $o->price, (string) $o->currency)).$e(OrionHostingDeals::orderNote($o)).' &middot; '.$e((OrionHostingVps::isOrder($o) ? 'VPS, ' : '').($typeWords[$o->type] ?? $o->type)).($o->country !== '' ? ' &middot; from '.$e($o->country) : '').'</td>'
                .'<td><span class="pill '.($o->status === 'done' ? 'ok' : 'bad').'">'.$e($o->status === 'done' ? 'approved' : $o->status).'</span></td><td><small>'.$e($o->handled_at ? Carbon::parse($o->handled_at)->format('j M Y') : '')
                .($o->pay_ref !== '' ? ' &middot; payment '.$e($o->pay_ref) : '').($o->admin_note !== '' ? ' &middot; '.$e($o->admin_note) : '').'</small></td></tr>';
        }
        $pastBlock = $pastRows === '' ? '' : '<details class="add"><summary>Earlier orders</summary><div class="scroll"><table><tr><th>Order</th><th>Member</th><th>Plan</th><th>Result</th><th>When</th></tr>'.$pastRows.'</table></div></details>';

        // ---- status notes
        $noteRows = '';
        foreach (OrionHosting::notes(7) as $n) {
            $over = $n->ended_at !== null;
            $noteRows .= '<tr><td><span class="pill '.($n->kind === 'problem' ? 'bad' : ($n->kind === 'info' ? '' : 'ok')).'">'.$e($n->kind).'</span></td><td><b>'.$e($n->title).'</b>'.($n->body ? '<br><small>'.nl2br($e($n->body)).'</small>' : '').'</td>'
                .'<td><small>'.$e(Carbon::parse($n->created_at)->format('j M, H:i')).($over ? '<br>over since '.$e(Carbon::parse($n->ended_at)->format('j M, H:i')) : '<br><b>showing now</b>').'</small></td>'
                .'<td class="acts">'.($over ? '' : self::form('/notes/'.(int) $n->id.'/end', '<button class="btn small">Mark as over</button>', 'inline')).self::form('/notes/'.(int) $n->id.'/delete', '<button class="btn red small">Delete</button>', 'inline').'</td></tr>';
        }
        $notesBlock = self::form('/notes', '<div class="fields">'
            .'<label class="f"><span>Kind</span><select name="kind"><option value="maintenance">Planned work</option><option value="problem">Problem</option><option value="info">News</option></select></label>'
            .self::field('Headline', 'title', '', 'text', 'required maxlength="120" placeholder="Short restart tonight at 11 pm"')
            .'</div>'.self::area('More (optional)', 'body', '', 2, 1500).'<div class="row"><button class="btn main small">Put it on the status page</button></div>')
            .($noteRows === '' ? '' : '<div class="scroll" style="margin-top:14px"><table><tr><th>Kind</th><th>Note</th><th>When</th><th>What to do</th></tr>'.$noteRows.'</table></div>');

        // ---- settings
        $eggList = '';
        foreach ($eggs as $egg) {
            if (in_array((int) $egg->nest_id, [1, 5], true)) {
                $eggList .= (int) $egg->id.' = '.$e($egg->name).' &nbsp; ';
            }
        }
        // the rows of "ways to pay": what is saved, plus two empty rows to add more
        $methods = OrionHosting::payMethods();
        $methodRows = '<div class="scroll"><table><tr><th>Name</th><th>Shown to</th><th>Details (address, ID or link)</th><th>Code</th></tr>';
        foreach (array_merge($methods, [null, null]) as $i => $m) {
            $who = $m['who'] ?? 'all';
            $methodRows .= '<tr><td><input type="text" name="pm['.$i.'][name]" value="'.$e($m['name'] ?? '').'" maxlength="40" placeholder="'.($m === null ? 'PayPal, USDT (TRC20), ...' : '').'"></td>'
                .'<td><select name="pm['.$i.'][who]"><option value="all"'.($who === 'all' ? ' selected' : '').'>Everyone</option><option value="home"'.($who === 'home' ? ' selected' : '').'>India only</option><option value="world"'.($who === 'world' ? ' selected' : '').'>Other countries only</option></select></td>'
                .'<td><input type="text" name="pm['.$i.'][details]" value="'.$e($m['details'] ?? '').'" maxlength="300" style="width:100%;min-width:260px"></td>'
                .'<td><input type="checkbox" name="pm['.$i.'][qr]" value="1"'.(! empty($m['qr']) ? ' checked' : '').'></td></tr>';
        }
        $methodRows .= '</table></div>';
        $geoAt = is_file(OrionHosting::geoFile(4)) ? filemtime(OrionHosting::geoFile(4)) : 0;
        $you = OrionHosting::countryOf(OrionHosting::visitorIp($request));
        $geo = ($geoAt > 0 ? 'loaded, last refreshed '.date('j M Y', $geoAt).' (refreshes itself every month)' : 'NOT LOADED YET: until it is, everyone sees the India prices')
            .'. You are seen as coming from: '.($you !== '' ? $you : 'unknown').'.';

        $more = OrionHostingAdminMore::settingsParts($s);
        $pay = OrionHostingPay::adminStatus();
        $sw = [OrionHostingAdminMore::class, 'sw'];
        $group = [OrionHostingAdminMore::class, 'group'];
        $hint = fn (string $text) => '<p class="hint">'.$text.'</p>';
        $settingsBlock = self::form('/settings',
            $group('set-renew', 'Renewing', 'How long servers last, and what happens when they are not renewed. Servers with renewing off are never touched.',
                '<div class="fields">'
                .self::field('Free server lasts (days)', 'free_days', $s['free_days'], 'number', 'min="1" max="365"')
                .self::field('One payment covers (days)', 'paid_days', $s['paid_days'], 'number', 'min="1" max="366"')
                .self::field('Renew button shows (days before the end)', 'renew_window', $s['renew_window'], 'number', 'min="1" max="30"')
                .self::field('Free server deleted after (days suspended)', 'delete_days', $s['delete_days'], 'number', 'min="0" max="60"')
                .'</div>'
                .$sw('Suspend servers that are not renewed', 'Free ones are deleted after the days above. Paid ones are only suspended, never deleted. Off: nothing is suspended, you only get a Discord line.', 'expire_on', OrionHosting::on('expire_on'))
                .$sw('Give stock back when a server is deleted', 'The plan gets its place back.', 'return_stock', OrionHosting::on('return_stock')))

            .$group('set-free', 'Free servers', 'What a member needs before getting a free server. One account can belong to one member only, so nobody collects free servers with many sign-ups. Paid plans never ask.',
                $sw('Discord connected', OrionHosting::linkOn('discord') ? '' : 'Discord login is not switched on in the panel, so this is not asked for.', 'free_needs_discord', OrionHosting::on('free_needs_discord'))
                .$sw('Google connected', OrionHosting::linkOn('google') ? '' : 'Google login is not set up in the panel, so this is not asked for.', 'free_needs_google', OrionHosting::on('free_needs_google')))

            .$group('set-pay', 'Payments', 'An order shows the member how to pay. Paid online, it is finished by itself; paid another way, the member types the payment number and you approve it. India sees '.$e($s['currency']).' prices, everyone else $.',
                $sw('Taking paid orders', 'Off: paid plans show "Orders closed".', 'orders_open', OrionHosting::on('orders_open'))
                .'<h4>Online</h4>'.$hint('Razorpay and NOWPayments. Keys are put in on the panel\'s command line (the settings are named in OrionHostingPay.php) and never shown here. NOWPayments calls back at <code>'.$e($pay['callback']).'</code>.')
                .$sw('Razorpay: UPI, cards, netbanking (orders in '.$e($s['currency']).')', 'Keys: '.$pay['razorpay'].'.', 'pay_razorpay', OrionHosting::on('pay_razorpay'))
                .$sw('NOWPayments: crypto (all orders)', 'Keys: '.$pay['crypto'].'.', 'pay_crypto', OrionHosting::on('pay_crypto'))
                .'<h4>UPI (India)</h4>'.$hint('With a UPI ID, every order in '.$e($s['currency']).' shows a code to scan with the amount and order number filled in.')
                .'<div class="fields">'
                .self::field('UPI ID', 'upi_id', $s['upi_id'], 'text', 'maxlength="80" placeholder="yourname@okaxis"')
                .self::field('Name shown in the UPI app', 'upi_name', $s['upi_name'], 'text', 'maxlength="60"')
                .self::field('Currency sign', 'currency', $s['currency'], 'text', 'maxlength="6"')
                .'</div>'
                .'<h4>Other ways to pay</h4>'.$hint('PayPal, crypto, a bank, anything. <code>{amount}</code> and <code>{order}</code> are filled in. A link becomes a button. "Code" also shows it as a code to scan. Empty the name to remove a row.')
                .$methodRows
                .'<h4>Pay for longer</h4>'.$more['periods']
                .'<h4>Payment notes</h4>'
                .self::area('Shown on orders in '.$s['currency'].' (India)', 'pay_text', $s['pay_text'], 3, 800)
                .self::area('Shown on orders in $ (other countries)', 'pay_text_intl', $s['pay_text_intl'], 3, 800))

            .$group('set-site', 'Website', 'The home page and its links.',
                self::field('Headline', 'hero_title', $s['hero_title'], 'text', 'maxlength="120"')
                .self::area('Text under the headline', 'hero_text', $s['hero_text'], 2, 400)
                .'<div class="fields">'
                .self::field('Contact email (shown on /contact)', 'contact_email', $s['contact_email'], 'email', 'maxlength="120"')
                .self::field('Discord invite link', 'discord_url', $s['discord_url'], 'url', 'maxlength="200" placeholder="https://discord.gg/..."')
                .self::field('Where the servers are', 'location', $s['location'], 'text', 'maxlength="80" placeholder="empty = never shown"')
                .'</div>'
                .$sw('Home page at the front address', 'Visitors who are not logged in see the home page instead of the login.', 'home_on_root', OrionHosting::on('home_on_root')))

            .$group('set-texts', 'Page texts', 'One point per line. The help page uses <code>#</code> for a question and <code>-</code> for a step.',
                self::area('Rules (/rules)', 'rules_text', $s['rules_text'], 6, 3000)
                .self::area('Refunds (/rules)', 'refund_text', $s['refund_text'], 4, 3000)
                .self::area('Privacy (/privacy)', 'privacy_text', $s['privacy_text'], 6, 3000)
                .$more['help'])

            .$group('set-care', 'Server care', 'Looking after servers on plans by itself. Members can switch each of these off for their own server under Manage.',
                $sw('Start servers again after a crash', 'A server that keeps crashing and is left off by the machine is started again, and its owner gets a mail. A server stopped on purpose (button or a typed stop) stays off. Gives up after the number below in one hour.', 'crash_on', OrionHosting::on('crash_on'))
                .'<div class="fields">'.self::field('Starts again at most (times an hour)', 'crash_restarts', $s['crash_restarts'], 'number', 'min="1" max="10"')
                .self::field('Daily backups start at (hour, India time)', 'backup_hour', $s['backup_hour'], 'number', 'min="0" max="23"').'</div>'
                .$sw('Daily backups', 'Every night, one backup per server on a plan that has backup places. Only the oldest daily backup is replaced, never the member\'s own. Copied to outside storage each night, where the machine has a copy job.', 'backup_on', OrionHosting::on('backup_on'))
                .$sw('Public server pages', 'Each server on a plan gets a page at /s/ID showing whether it is online, the players and the address. Not listed by search engines.', 'public_on', OrionHosting::on('public_on'))
                .$sw('Support tickets', 'Members ask for help on My servers. You answer under Tickets; they get it by mail.', 'tickets_on', OrionHosting::on('tickets_on'))
                .$sw('Giving servers away', 'A member can offer a server to another member, who accepts it. A free server only goes to someone without one.', 'gift_on', OrionHosting::on('gift_on'))
                .$sw('Warn me about the machines', 'A Discord line when a disk is 85% full or memory stays above 92%.', 'machine_warn', OrionHosting::on('machine_warn')))

            .$more['sleep']
            .OrionHostingCloud::settingsPart()
            .OrionHostingWatch::settingsPart()
            .OrionHostingProxy::settingsPart()
            .$more['invites']

            .$group('set-more', 'Advanced', 'Rarely changed.',
                self::area('VPS systems offered (one per line)', 'vps_os', $s['vps_os'], 3, 400)
                .self::field('Discord webhook for "back in stock" posts (optional)', 'announce_webhook', $s['announce_webhook'], 'url', 'maxlength="300"')
                .'<div class="fields">'
                .self::field('Minecraft types offered (numbers)', 'minecraft_types', $s['minecraft_types'])
                .self::field('Bot types offered (numbers)', 'bot_types', $s['bot_types'])
                .self::field('Ports never given out', 'reserved_ports', $s['reserved_ports'])
                .self::field('Country with the first price', 'home_country', $s['home_country'], 'text', 'maxlength="2"')
                .'</div>'
                .$hint('Type numbers: '.$eggList)
                .$hint('Country list: '.$e($geo)))

            .'<div class="row save"><button class="btn main">Save settings</button><span class="muted small">Saves every tab at once.</span></div>');

        $couponsBlock = OrionHostingAdminMore::couponsBlock();
        $ticketsBlock = OrionHostingTickets::block([self::class, 'form']);
        $tickets = OrionHostingTickets::openCount();
        $tHot = $tickets > 0 ? ' hot' : '';
        $invitesBlock = OrionHostingAdminMore::invitesBlock();

        $css = OrionHostingPages::css($l).<<<'CSS'
html{scroll-behavior:auto}
body{font-size:15px}
.side{min-width:0}
h2{font-size:21px;margin:0;scroll-margin-top:90px}
h3{font-size:15px;margin:22px 0 6px;scroll-margin-top:90px}
.card h3:first-child{margin-top:0}
.lead{color:var(--m);margin:4px 0 0;font-size:14px;max-width:820px}
code{background:var(--bg);border:1px solid var(--b8);border-radius:5px;padding:0 5px;font-size:13px}

/* top bar: one line */
.top{position:sticky;top:0;z-index:30;background:color-mix(in srgb,var(--bg) 92%,transparent);backdrop-filter:blur(10px);border-bottom:1px solid var(--b8)}
.top .in{max-width:1380px;margin:0 auto;padding:0 22px;height:60px;display:flex;align-items:center;gap:10px}
.top .brand{display:flex;align-items:center;gap:10px;font-weight:700;font-size:17px;white-space:nowrap}
.top .brand img{height:30px}
.top .brand span{color:var(--m);font-weight:600;padding-left:10px;border-left:1px solid var(--b7)}
.top .sp{flex:1}

/* side menu + main */
.shell{max-width:1380px;margin:0 auto;padding:0 22px 80px;display:grid;grid-template-columns:220px minmax(0,1fr);gap:30px}
.side nav{position:sticky;top:84px;display:flex;flex-direction:column;gap:2px;padding-top:24px}
.side a{display:flex;align-items:center;gap:8px;padding:9px 12px;border-radius:9px;color:var(--m);font-weight:500;font-size:14.5px;white-space:nowrap}
.side a:hover{background:var(--b9);color:var(--t)}
.side a.on{background:var(--b8);color:var(--t);box-shadow:inset 3px 0 0 var(--p)}
.side a .n{margin-left:auto;font-size:12px;font-weight:700;min-width:22px;text-align:center;padding:1px 7px;border-radius:99px;background:var(--b8);color:var(--m)}
.side a .n.hot{background:var(--p);color:#fff}
.side hr{border:0;border-top:1px solid var(--b8);margin:10px 4px}
.main{padding-top:24px;min-width:0}
.sec{margin-bottom:44px;scroll-margin-top:140px}
body.tabs .sec{margin-bottom:0}
.sec > header{display:flex;flex-wrap:wrap;align-items:flex-end;gap:10px 20px;margin-bottom:18px;padding-bottom:14px;border-bottom:1px solid var(--b8)}
.sec > header > div{flex:1;min-width:260px}

/* overview */
.stats{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:12px;margin-bottom:22px}
.stat{display:block;background:var(--b9);border:1px solid var(--b8);border-radius:var(--r);padding:14px 16px}
.stat:hover{border-color:var(--b7)}
.stat b{display:block;font-size:26px;line-height:1.2}
.stat span{color:var(--m);font-size:13px}
.stat .yes{color:var(--ok)} .stat .no{color:var(--m)}
.cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:14px}

.note{border-radius:var(--r);padding:12px 16px;margin:0 0 18px;font-weight:600}
.note.ok{background:color-mix(in srgb,var(--ok) 15%,var(--b9));border:1px solid color-mix(in srgb,var(--ok) 45%,transparent)}
.note.bad{background:color-mix(in srgb,var(--bad) 15%,var(--b9));border:1px solid color-mix(in srgb,var(--bad) 45%,transparent)}
.pill{display:inline-block;font-size:11.5px;font-weight:600;padding:1px 9px;border-radius:99px;background:var(--b8);color:var(--m);vertical-align:middle;white-space:nowrap}
.pill.ok{color:var(--ok);background:color-mix(in srgb,var(--ok) 13%,transparent)}
.pill.bad{color:var(--bad);background:color-mix(in srgb,var(--bad) 13%,transparent)}
.badtext{color:var(--bad)}
small,.small{font-size:13px;color:var(--m)}

/* tables */
.scroll{overflow-x:auto;border:1px solid var(--b8);border-radius:var(--r);background:var(--b9)}
table{border-collapse:collapse;width:100%;font-size:14px}
th{text-align:left;font-size:12px;text-transform:uppercase;letter-spacing:.05em;color:var(--m);padding:10px 14px;border-bottom:1px solid var(--b8);background:color-mix(in srgb,var(--b8) 40%,transparent);white-space:nowrap}
td{padding:12px 14px;border-bottom:1px solid var(--b8);vertical-align:top}
tr:last-child td{border-bottom:0}
tr:hover td{background:color-mix(in srgb,var(--b8) 25%,transparent)}
.acts{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
td.acts{display:table-cell;min-width:300px}
td.acts form{margin:0 0 6px}
td.acts form:last-child{margin:0}
form.inline{display:flex;flex-wrap:wrap;gap:6px;align-items:center}

/* forms */
input,select,textarea{background:var(--bg);border:1px solid var(--b7);border-radius:8px;color:var(--t);font:inherit;font-size:14px;padding:7px 10px;max-width:100%}
input:focus,select:focus,textarea:focus{outline:2px solid var(--p);outline-offset:0;border-color:var(--p)}
textarea{width:100%;resize:vertical;line-height:1.5}
.fields{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:14px;margin:12px 0}
.f{display:block;margin:12px 0}
.fields .f{margin:0}
.f span{display:block;font-size:12.5px;color:var(--m);margin-bottom:5px}
.f input,.f select{width:100%}
.row{display:flex;flex-wrap:wrap;gap:18px;align-items:center;margin:12px 0}
.tick{font-size:14px;display:flex;gap:8px;align-items:center;margin:6px 0}
.tick input{width:16px;height:16px;accent-color:var(--p)}
.btn.small{padding:6px 12px;font-size:13px}

/* plans */
.planrow{background:var(--b9);border:1px solid var(--b8);border-radius:var(--r);padding:16px 18px;margin-bottom:10px}
.planrow .head{display:flex;flex-wrap:wrap;gap:18px;align-items:center}
.planrow .what{flex:1;min-width:260px}
.planrow .stock{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.planrow .num{font-size:26px;font-weight:700;min-width:30px;text-align:right}
details summary{cursor:pointer;color:var(--m);font-size:13.5px;margin-top:10px}
details summary:hover{color:var(--t)}
details.add{background:var(--b9);border:1px dashed var(--b7);border-radius:var(--r);padding:6px 18px 14px;margin-top:10px}
details.add summary{color:var(--t);font-weight:600;font-size:15px}
a.u{text-decoration:underline}


@media(max-width:900px){
  .shell{grid-template-columns:minmax(0,1fr);gap:0;padding:0 14px 60px}
  .stats{grid-template-columns:repeat(2,minmax(0,1fr))}
  .side nav{position:static;flex-direction:row;overflow-x:auto;padding:12px 0;gap:6px;border-bottom:1px solid var(--b8)}
  .side a{padding:7px 12px;background:var(--b9)}
  .side a.on{box-shadow:inset 0 -2px 0 var(--p)}
  .side hr{display:none}
  .top .in{padding:0 14px}
  .top .btn{display:none}
  .top .btn.keep{display:inline-flex}
  td.acts{min-width:240px}
}
/* machines: now and the last 24 hours */
.usage{margin-top:12px}
.mm{display:grid;grid-template-columns:70px 1fr 46px;gap:10px;align-items:center;font-size:13.5px;margin:5px 0}
.mm span{color:var(--m)}
.mm b{text-align:right}
.mm .bar{height:9px;border-radius:99px;background:var(--b8);overflow:hidden}
.mm .bar i{display:block;height:100%;background:var(--p);border-radius:99px}
.mm .bar.hot i{background:var(--bad)}
.spark{display:block;width:100%;height:82px;margin-top:10px;background:var(--bg);border:1px solid var(--b8);border-radius:8px}
.spark .grid{stroke:var(--b8);stroke-width:1}
.key i{display:inline-block;width:9px;height:9px;border-radius:2px;margin:0 4px 0 8px;vertical-align:middle}
.key i:first-child{margin-left:0}
/* tickets */
.ticket{border-bottom:1px solid var(--b8);padding:10px 0}
.ticket:last-child{border-bottom:0}
.ticket summary{color:var(--t);font-size:14.5px;margin:0}
.thread{margin:10px 0}
.msg{background:var(--bg);border:1px solid var(--b8);border-radius:8px;padding:8px 12px;margin:6px 0;max-width:820px}
.msg.staff{border-color:color-mix(in srgb,var(--p) 50%,transparent);margin-left:30px}
.msg small{display:block;margin-bottom:2px}
.ticket textarea{max-width:820px}
/* settings screen: one group at a time */
#settings .card{padding:0;overflow:hidden}
#settings form{display:grid;grid-template-columns:200px minmax(0,1fr)}
#settings .tabsbar{grid-row:1 / span 50;border-right:1px solid var(--b8);padding:14px 10px;display:flex;flex-direction:column;gap:2px;background:color-mix(in srgb,var(--b8) 25%,transparent)}
#settings .tabsbar a{padding:8px 12px;border-radius:8px;color:var(--m);font-size:14px;font-weight:500}
#settings .tabsbar a:hover{color:var(--t);background:var(--b8)}
#settings .tabsbar a.on{color:var(--t);background:var(--b8);box-shadow:inset 3px 0 0 var(--p)}
.sgroup{padding:26px 30px;grid-column:2}
.sgroup + .sgroup{border-top:1px solid var(--b8)}
body.tabs .sgroup + .sgroup{border-top:0}
.shead{margin-bottom:18px;max-width:680px}
.shead h3{margin:0 0 4px!important;padding:0!important;border:0!important;font-size:18px!important}
.shead p{margin:0;color:var(--m);font-size:14px}
.sbody{max-width:860px}
.sbody h4{font-size:13px;text-transform:uppercase;letter-spacing:.05em;color:var(--m);margin:28px 0 6px;font-weight:600}
.hint{color:var(--m);font-size:13px;margin:0 0 10px}
.sbody .f span{font-size:13px;color:var(--t);opacity:.85;font-weight:500}
.sw{display:flex;align-items:center;justify-content:space-between;gap:20px;padding:14px 0;border-bottom:1px solid var(--b8);cursor:pointer}
.sw:last-child{border-bottom:0}
.sw .txt b{display:block;font-weight:600;font-size:14.5px}
.sw .txt small{display:block;margin-top:2px}
.switch{appearance:none;-webkit-appearance:none;flex:none;width:42px;height:24px;border-radius:99px;background:var(--b7);position:relative;cursor:pointer;transition:background .15s;margin:0;border:0;padding:0}
.switch::after{content:"";position:absolute;top:3px;left:3px;width:18px;height:18px;border-radius:50%;background:#fff;transition:left .15s}
.switch:checked{background:var(--p)}
.switch:checked::after{left:21px}
.switch:focus-visible{outline:2px solid var(--p);outline-offset:2px}
.row.save{grid-column:2;position:sticky;bottom:0;margin:0!important;padding:14px 30px!important;background:var(--b9);border-top:1px solid var(--b8);border-radius:0!important;display:flex;gap:14px;align-items:center}
#settings .sbody .scroll{margin-bottom:6px}
#settings .sbody td{padding:8px 10px}
@media(max-width:900px){
  #settings form{grid-template-columns:minmax(0,1fr)}
  #settings .tabsbar{grid-row:auto;flex-direction:row;overflow-x:auto;border-right:0;border-bottom:1px solid var(--b8);padding:10px}
  #settings .tabsbar a{white-space:nowrap}
  .sgroup,.row.save{grid-column:1;padding-left:18px!important;padding-right:18px!important}
}
CSS;

        $count = count($pending);
        $onPlans = DB::table(OrionHosting::SERVERS)->count();
        $byHand = Server::query()->whereNotIn('id', DB::table(OrionHosting::SERVERS)->pluck('server_id')->all())->count();
        $vpsCount = DB::table(OrionHostingVps::TABLE)->count();
        $openNotes = DB::table(OrionHosting::NOTES)->whereNull('ended_at')->count();
        $yes = fn (string $key) => OrionHosting::on($key) ? '<b class="yes">On</b>' : '<b class="no">Off</b>';
        $statOrders = $yes('orders_open');
        $statExpire = $yes('expire_on');
        $statSleep = $yes('sleep_on');
        $hot = $count > 0 ? ' hot' : '';
        $font = rawurlencode($l['font']);
        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Hosting - {$e($l['name'])}</title>
<link rel="icon" href="{$e($l['icon'])}">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family={$font}:wght@400;500;600;700&display=swap">
<style>{$css}</style>
</head>
<body>
<div class="top"><div class="in">
  <a class="brand" href="/admin"><img src="{$e($l['logo'])}" alt="{$e($l['name'])}"><span>Hosting</span></a>
  <span class="sp"></span>
  <a class="btn small" href="/home" target="_blank">Home page</a>
  <a class="btn small" href="/status" target="_blank">Status page</a>
  <a class="btn small keep" href="/admin">Back to Admin</a>
</div></div>
<div class="shell">
  <aside class="side"><nav>
    <a href="#overview">Overview</a>
    <a href="#orders">Orders <span class="n{$hot}">{$count}</span></a>
    <a href="#tickets">Tickets <span class="n{$tHot}">{$tickets}</span></a>
    <a href="#plans">Plans and stock</a>
    <a href="#servers">Servers <span class="n">{$onPlans}</span></a>
    <a href="#vps">VPS <span class="n">{$vpsCount}</span></a>
    <a href="#give">Give a server</a>
    <hr>
    <a href="#notes">Status notes <span class="n">{$openNotes}</span></a>
    <a href="#coupons">Coupons and invites</a>
    <a href="#settings">Settings</a>
  </nav></aside>
  <main class="main">
  {$notice}

  <section class="sec" id="overview">
    <header><div><h2>Overview</h2><p class="lead">Plans, stock, orders and the servers made through them. Only admins can open this page.</p></div></header>
    <div class="stats">
      <a class="stat" href="#orders"><b>{$count}</b><span>orders waiting for you</span></a>
      <a class="stat" href="#tickets"><b>{$tickets}</b><span>tickets waiting for an answer</span></a>
      <a class="stat" href="#servers"><b>{$onPlans}</b><span>servers on plans</span></a>
      <a class="stat" href="#servers"><b>{$byHand}</b><span>servers made by hand (never renewed)</span></a>
      <a class="stat" href="#settings">{$statOrders}<span>taking new orders</span></a>
      <a class="stat" href="#settings">{$statExpire}<span>suspend servers not renewed</span></a>
      <a class="stat" href="#sleeping">{$statSleep}<span>sleeping when empty</span></a>
    </div>
    <h3>Machines</h3>
    <div class="cards">{$machineCards}</div>
  </section>

  <section class="sec" id="orders">
    <header><div><h2>Orders waiting ({$count})</h2><p class="lead">New paid servers, renewals and upgrades wait here until you approve them. Approve after you got the money: it happens at once and the member gets a receipt by mail.</p></div></header>
    {$ordersBlock}
    {$pastBlock}
  </section>

  <section class="sec" id="tickets">
    <header><div><h2>Tickets ({$tickets} waiting)</h2><p class="lead">Questions from members, asked on My servers. Your answer goes to them by mail and shows on their page. A Discord line tells you about new ones.</p></div></header>
    <div class="card">{$ticketsBlock}</div>
  </section>

  <section class="sec" id="plans">
    <header><div><h2>Plans and stock</h2><p class="lead">Stock is how many more servers of a plan can be taken. At 0 the plan says "Out of stock". A plan also shows "Out of stock" when no machine has room for its size.</p></div></header>
    {$planBlocks}
    {$addPlan}
  </section>

  <section class="sec" id="servers">
    <header><div><h2>Servers</h2><p class="lead">Servers on a plan must be renewed before their date. <b>Renewing off</b> gives one no end date: never suspended or deleted for not renewing. "+ days" or a date turns it on again. <b>Take off the plan</b> makes it like a server made by hand (size stays).</p></div></header>
    {$serversBlock}
    {$handBlock}
  </section>

  <section class="sec" id="vps">
    <header><div><h2>VPS</h2><p class="lead">Machines you make by hand for a member, at any cloud provider. This page never makes, stops or deletes a machine and cannot cost you anything. After you approve a VPS order: make the machine, then type its address, login name and password here.</p></div></header>
    {$vpsBlock}
  </section>

  <section class="sec" id="give">
    <header><div><h2>Give a server</h2><p class="lead">Makes a server for a member straight away, without an order. Works even when the plan is out of stock.</p></div></header>
    <div class="card">{$giveBlock}</div>
  </section>

  <section class="sec" id="notes">
    <header><div><h2>Status notes</h2><p class="lead">A line for everyone: planned work, a problem you are on, or news. It shows on top of the status page and the home page until you mark it as over.</p></div></header>
    <div class="card">{$notesBlock}</div>
  </section>

  <section class="sec" id="coupons">
    <header><div><h2>Coupon codes and invites</h2><p class="lead">A code takes a percentage off an order. Members type it when ordering or renewing. Longer periods, the invite reward and the Discord role are under Settings.</p></div></header>
    <div class="card">{$couponsBlock}<h3 style="margin-top:26px">Who invited whom</h3>{$invitesBlock}</div>
  </section>

  <section class="sec" id="settings">
    <header><div><h2>Settings</h2><p class="lead">Pick a part on the left. One Save button saves all of them.</p></div></header>
    <div class="card">{$settingsBlock}</div>
  </section>
  </main>
</div>
<script src="/extensions/orion-hosting/admin.js?v={$e(OrionHosting::VERSION)}"></script>
</body>
</html>
HTML;

        return new Response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store, private']);
    }
}
