<?php

use App\Exceptions\DisplayException;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Orion Hosting: VPS plans. A VPS is a whole machine of its own (at any cloud provider) that the
 * owner makes BY HAND. Nothing in here talks to a cloud, and nothing in here
 * can cost money: it only keeps the list and the dates.
 *
 *   Plan       a plan with kind "vps" (Admin -> Hosting -> Plans). Stock is how many more the owner
 *              is willing to make.
 *   Free VPS   (price 0, since 2.3) asked for, not bought: the member says what it is for, the owner
 *              approves or rejects it (Admin -> Hosting -> Orders; nothing to pay). Discord and Google
 *              connected, one per member. After approval it is set up and typed in like a paid one;
 *              it then lasts "free_days" and Renew gives more at once. Not renewed: the member can
 *              still renew for "delete_days", then the owner wipes it and removes it (stock goes back).
 *   Order      the member picks the plan, a name and a system (Ubuntu, Debian, ...), and pays
 *              like for any other paid plan.
 *   Approve    the owner approves the order when the money is there. The VPS is now in the list
 *              as "being set up". The owner makes the machine, then types its address, login
 *              name and password into the list. That mails the member, and the paid days start
 *              then (not at the approval).
 *   Login      shown to the member on "My servers". The password is kept scrambled in the
 *              database and is never put in a mail.
 *   Renew      a renewal order, like a paid server. A reminder mail goes out a few days before.
 *   Ended      the member is told, and the owner gets a line in Discord to switch the machine
 *              off by hand. Nothing is switched off or deleted by itself.
 *
 * An order belongs to a VPS when its "os" field is filled in (see isOrder).
 *
 * Since 2.4 a FREE VPS can be made at Oracle by itself instead (OrionHostingCloud.php, the switches
 * under Settings -> Free VPS): approved by hand or automatically, then made, switched off, switched on
 * and deleted by the cloud helper. Those rows have cloud = 1. Paid VPS stay by hand.
 */
final class OrionHostingVps
{
    public const TABLE = 'orion_hosting_vps';

    /** After the end the member is told the machine is kept this many days before it may be removed. */
    public const KEEP_DAYS = 7;

    public static function isOrder(object $order): bool
    {
        return trim((string) ($order->os ?? '')) !== '';
    }

    /** The systems for a plan: a free VPS made at Oracle offers what the helper can make, everything else the owner's list. */
    public static function systemsFor(object $plan): array
    {
        return (float) $plan->price <= 0 && OrionHostingCloud::makesFree() ? array_keys(OrionHostingCloud::SYSTEMS) : self::systems();
    }

    /** The systems a member can pick from (setting "vps_os", one per line). */
    public static function systems(): array
    {
        $out = [];
        foreach (preg_split('/\R/', OrionHosting::setting('vps_os')) ?: [] as $line) {
            $line = mb_substr(trim($line), 0, 40);
            if ($line !== '' && ! in_array($line, $out, true)) {
                $out[] = $line;
            }
        }

        return $out === [] ? ['Ubuntu 24.04'] : $out;
    }

    /** "1 core", "2 cores", "1.5 cores" from the plan's CPU number (100 = one core). */
    public static function cores(object $plan): string
    {
        $n = max(0.5, round((int) $plan->cpu / 100, 1));

        return (fmod($n, 1.0) === 0.0 ? (string) (int) $n : (string) $n).($n === 1.0 ? ' core' : ' cores');
    }

    /** How many of a plan a member has or has asked for. */
    public static function held(int $userId, int $planId): int
    {
        return (int) DB::table(self::TABLE)->where('user_id', $userId)->where('plan_id', $planId)->count()
            + (int) DB::table(OrionHosting::ORDERS)->where('user_id', $userId)->where('plan_id', $planId)->where('status', 'pending')->where('type', 'new')->count();
    }

    public static function count(int $planId): int
    {
        return (int) DB::table(self::TABLE)->where('plan_id', $planId)->count();
    }

    // ------------------------------------------------------------------ the member's side

    public static function isFree(object $rowOrOrder): bool
    {
        return (float) ($rowOrOrder->price ?? 0) <= 0;
    }

    /** Places the order for a new VPS (called from OrionHosting::submit, which checked the plan and the name). */
    public static function order(Request $request, User $user, object $plan, string $name, string $currency): JsonResponse
    {
        $os = trim((string) $request->input('os'));
        if (! in_array($os, self::systemsFor($plan), true)) {
            throw new DisplayException('Pick a system from the list.');
        }
        if ((float) $plan->price <= 0) {
            return self::askFree($request, $user, $plan, $name, $os, $currency);
        }
        [$ok, , $why] = OrionHosting::availability($plan, $user);
        if (! $ok) {
            throw new DisplayException($why);
        }
        $id = OrionHosting::placeOrder($user, $plan, 'new', 0, $name, null, (string) $request->input('note'), $currency,
            ['os' => $os] + OrionHostingDeals::fromRequest($request), 'a new VPS named "'.$name.'" ('.$os.', '.self::cores($plan).', '.OrionHosting::size((int) $plan->memory).' memory)');

        return new JsonResponse(['ordered' => true, 'order' => $id]);
    }

    /**
     * A free VPS is asked for, not bought: the member says what it is for, the owner approves or rejects
     * it under Admin -> Hosting -> Orders (nothing to pay, no pay buttons). Same rules as a free server:
     * Discord and Google connected, one per member, stock.
     */
    private static function askFree(Request $request, User $user, object $plan, string $name, string $os, string $currency): JsonResponse
    {
        $missing = array_column(OrionHosting::missingLinks($user), 'name');
        if ($missing !== []) {
            throw new DisplayException('Connect your '.implode(' and ', $missing).' account first. A free VPS needs it, so everyone gets a fair share.');
        }
        $why = mb_substr(trim((string) $request->input('note')), 0, 300);
        if (mb_strlen($why) < 10) {
            throw new DisplayException('Tell us in a sentence what you will use the VPS for. We read every request.');
        }
        [$ok, , $reason] = OrionHosting::availability($plan, $user);
        if (! $ok) {
            throw new DisplayException($reason);
        }
        $id = DB::table(OrionHosting::ORDERS)->insertGetId([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'plan_name' => $plan->name, 'price' => 0, 'currency' => $currency,
            'country' => OrionHosting::$country, 'egg_id' => 0, 'server_name' => $name, 'status' => 'pending', 'type' => 'new',
            'target_server_id' => null, 'note' => $why, 'os' => $os, 'months' => 1, 'coupon' => '', 'full_price' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if (OrionHostingCloud::approvesFree()) {
            // approved at once (setting "Approving a request: automatic"); a failure leaves it waiting for the owner
            try {
                $line = OrionHosting::oneAtATime(fn () => OrionHostingAdmin::approveOrder($id, ''));
                OrionHosting::tellOwner('**Free VPS request #'.$id.' approved by itself** for '.$user->username.' ('.$user->email.'): "'.$name.'". **What for:** '.$why.' '.$line);

                return new JsonResponse(['ordered' => true, 'order' => $id, 'free' => true, 'approved' => true]);
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: automatic approval of free VPS request '.$id.' failed: '.$e->getMessage());
                OrionHosting::tellOwner('**Free VPS request #'.$id.'** could not be approved by itself ('.$e->getMessage().'). It waits under Admin -> Hosting -> Orders.');
            }
        }
        OrionHosting::tellOwner('**Free VPS request #'.$id.'** from '.$user->username.' ('.$user->email.'): "'.$name.'", '.$os.'. **What for:** '.$why
            .' Approve or reject it under Admin -> Hosting -> Orders.');
        OrionHosting::mail($user, 'We got your free VPS request', [
            'We got your request for a free VPS named **'.$name.'** ('.$plan->name.', '.$os.').',
            'We look at every request by hand, usually within a day, and mail you either way.',
            'If it is accepted, we set the machine up and mail you when it is ready. It is free for '.OrionHosting::days('free_days').' days at a time: press Renew on "My servers" to keep it.',
        ], 'Open My servers', url('/my-servers'));

        return new JsonResponse(['ordered' => true, 'order' => $id, 'free' => true]);
    }

    /** The member's VPS list for "My servers". */
    public static function mine(User $user): array
    {
        $window = OrionHosting::days('renew_window');
        $out = [];
        foreach (DB::table(self::TABLE)->where('user_id', $user->id)->orderBy('id')->get() as $row) {
            $waiting = DB::table(OrionHosting::ORDERS)->where('vps_id', $row->id)->where('status', 'pending')->value('id');
            $ready = trim((string) $row->address) !== '';
            $until = $row->paid_until ? Carbon::parse($row->paid_until) : null;
            $free = self::isFree($row);
            $state = 'ok';
            $line = '';
            $canRenew = false;
            $cloud = (int) ($row->cloud ?? 0) === 1;
            if ((int) $row->stage === 3) {
                $state = 'ended';
                $line = 'Ended and being deleted. It goes to someone else now.';
            } elseif (! $ready) {
                $state = 'setup';
                $line = $cloud
                    ? 'Accepted. Your machine is being made, this takes a few minutes. You get a mail with the login as soon as it is ready, and its days start then.'
                    : ($free ? 'Accepted. ' : 'Paid. ').'We are setting it up by hand. You get a mail as soon as it is ready, and its days start then.';
            } elseif ($until !== null) {
                if ((int) $row->stage === 2 || $until->isPast()) {
                    $state = 'ended';
                    $last = $until->copy()->addDays(OrionHosting::days('delete_days', 0));
                    $line = $free
                        ? ($last->isFuture() ? 'Ended '.$until->format('j M Y, H:i').'. Renew before '.$last->format('j M, H:i').' to get it back; after that it goes to someone else.' : 'Ended '.$until->format('j M Y, H:i').'. It goes to someone else now.')
                        : 'Ended '.$until->format('j M Y, H:i').'. It is switched off. Renew to get it back as it was.';
                    $canRenew = ! $free || $last->isFuture();
                } elseif ($until->lte(now()->addDays($window))) {
                    $state = 'due';
                    $line = 'Ends '.$until->diffForHumans().' ('.$until->format('j M, H:i').'). Renew to keep it.';
                    $canRenew = true;
                } else {
                    $line = 'Good until '.$until->format('j M Y, H:i').'. You can renew from '.$until->copy()->subDays($window)->format('j M').'.';
                }
            }
            $password = '';
            if ($ready && $row->secret !== null && $row->secret !== '') {
                try {
                    $password = (string) decrypt($row->secret);
                } catch (\Throwable) {
                    $password = '';
                }
            }
            $out[] = [
                'id' => (int) $row->id,
                'name' => $row->name,
                'plan' => $row->plan_name,
                'price' => OrionHosting::money((float) $row->price, (string) $row->currency),
                'free' => $free,
                'os' => $row->os,
                'state' => $state,
                'line' => $line,
                'address' => $ready ? (string) $row->address : '',
                'login' => $ready ? (string) $row->login : '',
                'password' => $password,
                'info' => (string) $row->info,
                'can_renew' => $canRenew && $waiting === null && ($free || OrionHosting::on('orders_open')),
                'order_waiting' => $waiting === null ? null : (int) $waiting,
            ];
        }

        return $out;
    }

    /** "Renew" on a VPS: places a renewal order. */
    public static function renew(Request $request, int $id): JsonResponse
    {
        OrionHosting::ready();
        OrionHosting::enter($request);
        $user = $request->user();
        $row = DB::table(self::TABLE)->where('id', $id)->where('user_id', $user->id)->first();
        if ($row === null) {
            throw new DisplayException('That VPS is not in your list.');
        }
        if ($row->paid_until === null) {
            throw new DisplayException('This VPS has no end date yet, so there is nothing to renew.');
        }
        if (self::isFree($row)) {
            return self::renewFree($user, $row);
        }
        if (! OrionHosting::on('orders_open')) {
            throw new DisplayException('Orders are closed for the moment.');
        }
        $until = Carbon::parse($row->paid_until);
        $window = OrionHosting::days('renew_window');
        if ((int) $row->stage !== 2 && $until->gt(now()->addDays($window))) {
            throw new DisplayException('It is too early. You can renew from '.$until->copy()->subDays($window)->format('j M').' on.');
        }
        if (DB::table(OrionHosting::ORDERS)->where('vps_id', $row->id)->where('status', 'pending')->exists()) {
            throw new DisplayException('There is already an order waiting for this VPS.');
        }
        OrionHosting::limit($user);
        // Renewed in the currency it was bought in, at the plan's price of today.
        $plan = OrionHosting::plan((int) $row->plan_id) ?? (object) ['id' => $row->plan_id, 'name' => $row->plan_name, 'price' => $row->price, 'price_usd' => $row->price];
        if (($spec = OrionHosting::specOf($row)) !== null) {
            $plan = OrionHosting::sized($plan, $spec, false);      // "pick your size": renewed at its own size
        }
        $order = OrionHosting::placeOrder($user, $plan, 'renew', 0, (string) $row->name, null, '', (string) $row->currency,
            ['os' => $row->os !== '' ? $row->os : 'VPS', 'vps_id' => (int) $row->id] + OrionHostingDeals::fromRequest($request), 'renewing the VPS "'.$row->name.'"');

        return new JsonResponse(['ordered' => true, 'order' => $order]);
    }

    /** A free VPS: Renew gives the next free days at once (in the renew window, or up to delete_days after the end). */
    private static function renewFree(User $user, object $row): JsonResponse
    {
        $until = Carbon::parse($row->paid_until);
        $window = OrionHosting::days('renew_window');
        $ended = (int) $row->stage === 2 || $until->isPast();
        if (! $ended && $until->gt(now()->addDays($window))) {
            throw new DisplayException('It is too early. You can renew from '.$until->copy()->subDays($window)->format('j M').' on.');
        }
        if ((int) $row->stage === 3 || ($ended && $until->copy()->addDays(OrionHosting::days('delete_days', 0))->isPast())) {
            throw new DisplayException('This free VPS ended too long ago and goes to someone else. You can ask for a new one when there is stock.');
        }
        $days = OrionHosting::days('free_days');
        $new = ($until->isFuture() ? $until->copy() : now())->addDays($days);
        DB::table(self::TABLE)->where('id', $row->id)->update(['paid_until' => $new, 'stage' => 0, 'warned_at' => null, 'updated_at' => now()]);
        OrionHosting::mail($user, 'Free VPS "'.$row->name.'" renewed until '.$new->format('j M Y'), [
            'Your free VPS **'.$row->name.'** is renewed until **'.$new->format('j M Y, H:i').'**.',
            'Press Renew again in '.$days.' days to keep it.',
        ], 'Open My servers', url('/my-servers'));
        if ($ended && (int) ($row->cloud ?? 0) === 1) {
            OrionHostingCloud::queue((int) $row->id, 'start');      // switched on again at Oracle by itself
            OrionHosting::tellOwner('Free VPS renewed after it ended: "'.$row->name.'" ('.$user->username.'). It is being switched on again at Oracle by itself.');
        } elseif ($ended) {
            OrionHosting::tellOwner('**Free VPS renewed after it ended**: "'.$row->name.'" ('.$user->username.', '.$row->address.'). If you switched it off, START IT AGAIN.');
        }

        return new JsonResponse(['renewed' => true, 'until' => $new->format('j M Y')]);
    }

    // ------------------------------------------------------------------ the owner's side

    /** Approves a VPS order (called from OrionHostingAdmin::orderApprove). Returns the line for the owner. */
    public static function approve(object $order, User $user, ?object $plan, string $note): string
    {
        $id = (int) $order->id;
        if (self::isFree($order)) {
            if ($order->type !== 'new' || $plan === null) {
                throw new \InvalidArgumentException('That free VPS request can no longer be approved (its plan is gone). Reject it instead.');
            }
            $cloud = OrionHostingCloud::makesFree();
            $os = $cloud && ! isset(OrionHostingCloud::SYSTEMS[$order->os]) ? OrionHostingCloud::SYSTEM : (string) $order->os;
            $vps = DB::table(self::TABLE)->insertGetId([
                'user_id' => $user->id, 'plan_id' => $plan->id, 'plan_name' => $order->plan_name, 'price' => 0, 'currency' => $order->currency,
                'name' => $order->server_name, 'os' => $os, 'spec' => null, 'created_at' => now(), 'updated_at' => now(),
            ] + ($cloud ? ['cloud' => 1, 'login' => OrionHostingCloud::SYSTEMS[$os], 'secret' => encrypt(OrionHostingCloud::password())] : []));
            OrionHosting::takeStock((int) $plan->id);
            DB::table(OrionHosting::ORDERS)->where('id', $id)->update(['status' => 'done', 'vps_id' => $vps, 'handled_at' => now(), 'updated_at' => now(), 'admin_note' => $note]);
            if ($cloud) {
                OrionHostingCloud::queue((int) $vps, 'make');
                OrionHosting::mail($user, 'Your free VPS request was accepted', array_values(array_filter([
                    'Good news: your request for a free VPS **'.$order->server_name.'** was accepted.',
                    'Your machine is being made now ('.$os.($os !== $order->os ? ': '.$order->os.' is not offered for free machines any more' : '').'). It takes a few minutes. You get another mail with the login as soon as it is ready, and its '.OrionHosting::days('free_days').' free days start then.',
                    $note !== '' ? 'Note from us: '.$note : null,
                ])), 'Open My servers', url('/my-servers'));

                return 'Free VPS request #'.$id.' approved and the member was told. The machine is being made at Oracle by itself (a few minutes; the cloud helper '
                    .(($seen = OrionHostingCloud::seen()) !== null && $seen < 180 ? 'is answering' : 'IS NOT ANSWERING right now, so it waits').'). The member gets the login by mail when it is ready; you get a Discord line either way.';
            }
            OrionHosting::mail($user, 'Your free VPS request was accepted', array_values(array_filter([
                'Good news: your request for a free VPS **'.$order->server_name.'** ('.$order->os.') was accepted.',
                'We are setting it up by hand now. You get another mail with the login as soon as it is ready. Its '.OrionHosting::days('free_days').' free days start then.',
                $note !== '' ? 'Note from us: '.$note : null,
            ])), 'Open My servers', url('/my-servers'));

            return 'Free VPS request #'.$id.' approved and the member was told. NOW SET UP THE MACHINE ('.$order->os.', '.self::cores($plan).', '.OrionHosting::size((int) $plan->memory).' memory, '
                .OrionHosting::size((int) $plan->disk).' disk), then type its address and login under "VPS" on this page. Its '.OrionHosting::days('free_days').' free days start when you save them.';
        }
        $days = OrionHostingDeals::daysOf($order);      // an order for several months gives several times the days
        $head = array_values(array_filter([
            'Thank you. We got your payment.',
            '**Receipt for order #'.$id.'**  ',
            '**Plan:** '.$order->plan_name.'  ',
            '**Paid:** '.OrionHosting::money((float) $order->price, (string) $order->currency).'  ',
            $order->pay_ref !== '' ? '**Payment number:** '.$order->pay_ref.'  ' : null,
            '**Date:** '.now()->format('j M Y, H:i'),
            $note !== '' ? 'Note from us: '.$note : null,
        ]));

        if ($order->type === 'new') {
            if ($plan === null) {
                throw new \InvalidArgumentException('The plan of this order no longer exists. Reject the order instead.');
            }
            $vps = DB::table(self::TABLE)->insertGetId([
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'plan_name' => $order->plan_name,
                'price' => $order->price,
                'currency' => $order->currency,
                'name' => $order->server_name,
                'os' => $order->os,
                'spec' => $order->spec ?? null,      // "pick your size": kept for renewals
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            OrionHosting::takeStock((int) $plan->id);
            DB::table(OrionHosting::ORDERS)->where('id', $id)->update(['status' => 'done', 'vps_id' => $vps, 'handled_at' => now(), 'updated_at' => now(), 'admin_note' => $note]);
            OrionHosting::mail($user, 'Receipt for order #'.$id, array_merge($head, [
                '**What:** New VPS "'.$order->server_name.'" ('.$order->os.')',
                'We are setting your VPS up by hand now. You get another mail as soon as it is ready. Its '.$days.' days start then, not today.',
            ]), 'Open My servers', url('/my-servers'));

            return 'Order #'.$id.' approved and the member got a receipt. NOW MAKE THE MACHINE ('.$order->os.', '.self::cores($plan).', '.OrionHosting::size((int) $plan->memory).' memory, '
                .OrionHosting::size((int) $plan->disk).' disk), then type its address and login under "VPS" on this page. The member\'s '.$days.' days start when you save them.';
        }

        $row = DB::table(self::TABLE)->where('id', (int) $order->vps_id)->first();
        if ($row === null) {
            throw new \InvalidArgumentException('The VPS of this order is no longer in the list. Reject the order instead.');
        }
        $from = $row->paid_until !== null && Carbon::parse($row->paid_until)->isFuture() ? Carbon::parse($row->paid_until) : now();
        $until = $from->copy()->addDays($days);
        $wasEnded = (int) $row->stage === 2;
        DB::table(self::TABLE)->where('id', $row->id)->update(['paid_until' => $until, 'stage' => 0, 'warned_at' => null, 'updated_at' => now()]);
        DB::table(OrionHosting::ORDERS)->where('id', $id)->update(['status' => 'done', 'handled_at' => now(), 'updated_at' => now(), 'admin_note' => $note]);
        OrionHosting::mail($user, 'Receipt for order #'.$id, array_merge($head, [
            '**What:** Renewal of the VPS "'.$row->name.'"  ',
            '**Good until:** '.$until->format('j M Y, H:i'),
            $wasEnded ? 'It was switched off. We switch it on again shortly.' : 'You get a mail a few days before it runs out.',
        ]), 'Open My servers', url('/my-servers'));

        return 'Order #'.$id.' approved. The VPS "'.$row->name.'" is renewed until '.$until->format('j M Y').'. The member got a receipt.'
            .($wasEnded ? ' IT HAD ENDED: start the machine again.' : '');
    }

    /** The owner typed in (or changed) the address and login of a VPS. */
    public static function save(Request $r, int $id): string
    {
        $row = DB::table(self::TABLE)->where('id', $id)->first();
        if ($row === null) {
            throw new \InvalidArgumentException('That VPS is no longer in the list.');
        }
        $address = trim((string) $r->input('address'));
        $login = trim((string) $r->input('login'));
        $password = (string) $r->input('password');
        $info = mb_substr(trim((string) $r->input('info')), 0, 300);
        if (! preg_match('/^[A-Za-z0-9.\-:\[\]]{3,120}$/', $address)) {
            throw new \InvalidArgumentException('Type the address of the machine: its IP address or name (letters, digits, dots; a port like :22 is fine).');
        }
        if (! preg_match('/^[A-Za-z0-9._\-]{1,60}$/', $login)) {
            throw new \InvalidArgumentException('Type the login name (for example root or ubuntu).');
        }
        if (mb_strlen($password) > 200) {
            throw new \InvalidArgumentException('That password is too long.');
        }
        $first = trim((string) $row->address) === '';
        if ($first && $password === '') {
            throw new \InvalidArgumentException('Type the password of the machine too. The member needs it for the first login.');
        }
        // the days of the order this VPS was bought with (several months at once = more days)
        $bought = DB::table(OrionHosting::ORDERS)->where('vps_id', $row->id)->where('type', 'new')->where('status', 'done')->orderByDesc('id')->first();
        $days = self::isFree($row) ? OrionHosting::days('free_days') : ($bought !== null ? OrionHostingDeals::daysOf($bought) : OrionHosting::days('paid_days'));
        $data = ['address' => $address, 'login' => $login, 'info' => $info, 'updated_at' => now()];
        if ($password !== '') {
            $data['secret'] = encrypt($password);
        }
        $until = $row->paid_until ? Carbon::parse($row->paid_until) : null;
        if ($until === null) {
            $until = now()->addDays($days);
            $data['paid_until'] = $until;
            $data['stage'] = 0;
        }
        DB::table(self::TABLE)->where('id', $id)->update($data);

        $user = User::query()->find($row->user_id);
        $changed = $address !== (string) $row->address || $login !== (string) $row->login || $password !== '';
        if ($user !== null && ($first || ($changed && $r->boolean('tell')))) {
            OrionHosting::mail($user, $first ? 'Your VPS "'.$row->name.'" is ready' : 'New login details for your VPS "'.$row->name.'"', array_values(array_filter([
                $first ? 'Your VPS **'.$row->name.'** ('.$row->plan_name.', '.$row->os.') is ready.' : 'The login details of your VPS **'.$row->name.'** changed.',
                '**Address:** '.$address.'  ',
                '**Login name:** '.$login.'  ',
                '**Password:** shown on "My servers" on our website (we never put passwords in a mail)',
                'To connect, open a terminal and type: `ssh '.$login.'@'.$address.'`',
                $first ? 'Change the password after your first login (type `passwd`).' : null,
                '**Good until:** '.$until->format('j M Y, H:i'),
                self::isFree($row) ? 'It is free: press Renew on "My servers" once every '.OrionHosting::days('free_days').' days to keep it.' : null,
                $info !== '' ? 'Note from us: '.$info : null,
            ])), 'Open My servers', url('/my-servers'));
        }

        return 'Saved "'.$row->name.'".'.($first ? ' The member got a mail that it is ready. Good until '.$until->format('j M Y').'.' : ($changed && $r->boolean('tell') ? ' The member got a mail.' : ''));
    }

    /** A machine made at Oracle is ready (OrionHostingCloud::done): saves the address, starts its days, mails the member. */
    public static function ready(int $id, string $address, string $login, string $info): string
    {
        $row = DB::table(self::TABLE)->where('id', $id)->first();
        if ($row === null) {
            return 'It is no longer on the list.';
        }
        $first = trim((string) $row->address) === '';
        $until = $row->paid_until ? Carbon::parse($row->paid_until) : now()->addDays(OrionHosting::days('free_days'));
        DB::table(self::TABLE)->where('id', $id)->update(['address' => $address, 'login' => $login, 'paid_until' => $until, 'stage' => 0, 'updated_at' => now()]
            + ($info !== '' ? ['info' => mb_substr($info, 0, 300)] : []));
        $user = User::query()->find($row->user_id);
        if ($user !== null && $first) {
            OrionHosting::mail($user, 'Your VPS "'.$row->name.'" is ready', [
                'Your free VPS **'.$row->name.'** ('.$row->os.', 1 GB memory) is ready.',
                '**Address:** '.$address.'  ',
                '**Login name:** '.$login.'  ',
                '**Password:** shown on "My servers" on our website (we never put passwords in a mail)',
                'To connect, open a terminal and type: `ssh '.$login.'@'.$address.'`',
                'Change the password after your first login (type `passwd`). If the login does not work at once, wait two minutes: the machine is still finishing its setup.',
                'Open to the internet: ports 22 (login), 80 and 443 (websites), 25565 (Minecraft) and 19132 UDP (Bedrock). From the machine you can reach websites and downloads (ports 80 and 443); other ports going out are closed.',
                '**Good until:** '.$until->format('j M Y, H:i'),
                'It is free: press Renew on "My servers" once every '.OrionHosting::days('free_days').' days to keep it.',
            ], 'Open My servers', url('/my-servers'));
        }

        return 'Good until '.$until->format('j M Y').'.'.($first && $user !== null ? ' The member got a mail that it is ready.' : '');
    }

    /** The owner sets the end date by hand: +days, a date, or none. */
    public static function paid(Request $r, int $id): string
    {
        $row = DB::table(self::TABLE)->where('id', $id)->first();
        if ($row === null) {
            throw new \InvalidArgumentException('That VPS is no longer in the list.');
        }
        if ($r->boolean('clear')) {
            DB::table(self::TABLE)->where('id', $id)->update(['paid_until' => null, 'stage' => 0, 'warned_at' => null, 'updated_at' => now()]);

            return '"'.$row->name.'" has no end date now.';
        }
        if (trim((string) $r->input('until')) !== '' && ! $r->has('days')) {
            $until = Carbon::parse((string) $r->input('until'))->endOfDay();
        } else {
            $from = $row->paid_until !== null && Carbon::parse($row->paid_until)->isFuture() ? Carbon::parse($row->paid_until) : now();
            $until = $from->copy()->addDays(max(1, min(366, (int) $r->input('days', 30))));
        }
        DB::table(self::TABLE)->where('id', $id)->update(['paid_until' => $until, 'stage' => $until->isFuture() ? 0 : (int) $row->stage, 'warned_at' => null, 'updated_at' => now()]);

        return '"'.$row->name.'" is good until '.$until->format('j M Y').'.';
    }

    /** Takes a VPS off the list. The machine itself is the owner's to delete. */
    public static function remove(int $id): string
    {
        $row = DB::table(self::TABLE)->where('id', $id)->first();
        if ($row === null) {
            throw new \InvalidArgumentException('That VPS is already gone from the list.');
        }
        if ((int) ($row->cloud ?? 0) === 1) {
            // made at Oracle: the helper deletes the machine first; the row goes when that is done
            DB::table(self::TABLE)->where('id', $id)->update(['stage' => 3, 'updated_at' => now()]);
            OrionHostingCloud::queue($id, 'delete');

            return '"'.$row->name.'" is being deleted at Oracle (machine and disk). It leaves this list, and its place goes back into stock, when that is done; you get a Discord line. The member was not mailed.';
        }

        return self::forget($id);
    }

    /** Takes a VPS off the list: pending orders for it are closed, and its place goes back into stock. */
    public static function forget(int $id): string
    {
        $row = DB::table(self::TABLE)->where('id', $id)->first();
        if ($row === null) {
            return 'It was already gone from the list.';
        }
        DB::table(self::TABLE)->where('id', $id)->delete();
        DB::table(OrionHosting::ORDERS)->where('vps_id', $id)->where('status', 'pending')
            ->update(['status' => 'rejected', 'admin_note' => 'This VPS was removed.', 'handled_at' => now(), 'updated_at' => now()]);
        $back = '';
        if (OrionHosting::on('return_stock') && ($plan = OrionHosting::plan((int) $row->plan_id)) !== null) {
            DB::table(OrionHosting::PLANS)->where('id', $plan->id)->increment('stock');
            OrionHosting::stockChanged((int) $plan->id, (int) $plan->stock);
            $back = ' Its place went back into the stock of '.$plan->name.'.';
        }

        return '"'.$row->name.'" is off the list.'.$back.' The machine itself is NOT touched: delete it where you made it, or it keeps costing. The member was not mailed.';
    }

    // ------------------------------------------------------------------ reminders and the end

    /** Runs with the renew check, every 15 minutes. Only mails and Discord lines: nothing is switched off by this. */
    public static function lifecycle(): void
    {
        foreach (DB::table(self::TABLE)->whereNotNull('paid_until')->where('stage', '<', 2)->get() as $row) {
            try {
                $owner = User::query()->find($row->user_id);
                $who = $owner ? $owner->username : 'someone';
                $until = Carbon::parse($row->paid_until);
                $price = OrionHosting::money((float) $row->price, (string) $row->currency);
                $free = self::isFree($row);
                $how = $free
                    ? 'Open "My servers" on our website and press Renew: it is free, and gives '.OrionHosting::days('free_days').' more days at once.'
                    : 'Open "My servers" on our website and press Renew to place the order for the next '.OrionHosting::days('paid_days').' days ('.$price.').';

                if ($until->isFuture()) {
                    if ((int) $row->stage === 0 && $until->copy()->subDays(min(OrionHosting::days('renew_window'), 3))->isPast()) {
                        DB::table(self::TABLE)->where('id', $row->id)->update(['stage' => 1]);
                        if ($owner) {
                            OrionHostingWatch::alert($owner, 'Renew your VPS "'.$row->name.'" before '.$until->format('j M'), [
                                'Your VPS **'.$row->name.'** ('.$row->plan_name.') runs out on **'.$until->format('j M Y, H:i').'**.',
                                $how,
                                $free
                                    ? 'If it is not renewed it is switched off, and '.OrionHosting::days('delete_days', 0).' days later it goes to someone else with its files wiped.'
                                    : 'If it is not renewed it is switched off. It is kept for '.self::KEEP_DAYS.' days after that, so you can still renew and get it back as it was.',
                            ], 'Renew now', url('/my-servers'));
                        }
                    }

                    continue;
                }

                $waiting = DB::table(OrionHosting::ORDERS)->where('vps_id', $row->id)->where('status', 'pending')->value('id');
                if ($waiting !== null) {
                    if ($row->warned_at === null) {
                        DB::table(self::TABLE)->where('id', $row->id)->update(['warned_at' => now()]);
                        OrionHosting::tellOwner('**VPS time ended**: "'.$row->name.'" ('.$row->plan_name.', '.$who.') ran out on '.$until->format('j M Y').'. Order #'.$waiting.' is waiting for it: approve or reject that order under Admin -> Hosting.');
                    }

                    continue;
                }

                DB::table(self::TABLE)->where('id', $row->id)->update(['stage' => 2, 'updated_at' => now()]);
                if ($free) {
                    $last = $until->copy()->addDays(OrionHosting::days('delete_days', 0));
                    if ($owner) {
                        OrionHostingWatch::alert($owner, 'Your free VPS "'.$row->name.'" has ended', [
                            'Your free VPS **'.$row->name.'** was not renewed, so it is being switched off.',
                            '**Renew before '.$last->format('j M Y, H:i').'** and you get it back as it was. After that it goes to someone else and its files are wiped.',
                        ], 'Renew now', url('/my-servers'));
                    }
                    if ((int) ($row->cloud ?? 0) === 1) {
                        OrionHostingCloud::queue((int) $row->id, 'stop');
                        OrionHosting::tellOwner('Free VPS ended: "'.$row->name.'" ('.$who.', '.$row->address.') was not renewed. It is being switched off at Oracle by itself, and deleted there on '.$last->format('j M, H:i').' if it is not renewed by then.');
                    } else {
                        OrionHosting::tellOwner('**Free VPS ended**: "'.$row->name.'" ('.$who.', '.$row->address.') was not renewed. SWITCH IT OFF. If it is not renewed by '.$last->format('j M, H:i')
                            .', wipe it (or set it up fresh) and remove it under Admin -> Hosting -> VPS: its place then goes back into the free VPS stock.');
                    }

                    continue;
                }
                if ($owner) {
                    OrionHostingWatch::alert($owner, 'Your VPS "'.$row->name.'" has ended', [
                        'Your VPS **'.$row->name.'** ('.$row->plan_name.') was not renewed, so it is being switched off.',
                        '**Nothing is deleted yet.** It is kept for '.self::KEEP_DAYS.' days. Renew in that time and you get it back as it was. After that it can be removed for good.',
                        $how,
                    ], 'Renew now', url('/my-servers'));
                }
                OrionHosting::tellOwner('**VPS ended**: "'.$row->name.'" ('.$row->plan_name.', '.$who.', '.$row->address.') was not renewed. SWITCH IT OFF where you made it so it stops costing. '
                    .'The member was told it is kept '.self::KEEP_DAYS.' days. After that, delete the machine and remove it under Admin -> Hosting -> VPS.');
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: VPS check failed for '.$row->id.': '.$e->getMessage());
            }
        }

        // Free VPS made at Oracle, ended and not renewed for "delete_days": deleted there by the helper.
        foreach (DB::table(self::TABLE)->where('cloud', 1)->where('stage', 2)->where('price', '<=', 0)->whereNotNull('paid_until')->get() as $row) {
            try {
                $last = Carbon::parse($row->paid_until)->addDays(OrionHosting::days('delete_days', 0));
                if ($last->isFuture() || DB::table(OrionHosting::ORDERS)->where('vps_id', $row->id)->where('status', 'pending')->exists()) {
                    continue;
                }
                DB::table(self::TABLE)->where('id', $row->id)->update(['stage' => 3, 'updated_at' => now()]);
                OrionHostingCloud::queue((int) $row->id, 'delete');
                if (($owner = User::query()->find($row->user_id)) !== null) {
                    OrionHostingWatch::alert($owner, 'Your free VPS "'.$row->name.'" was deleted', [
                        'Your free VPS **'.$row->name.'** was not renewed in time, so it is deleted now, with its files.',
                        'You can ask for a new one on "My servers" whenever there is stock.',
                    ], 'Open My servers', url('/my-servers'));
                }
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: deleting free VPS '.$row->id.' failed: '.$e->getMessage());
            }
        }
    }
}
