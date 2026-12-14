<?php

// Orion Hosting: prices that are not the plain monthly price, and rewards (added in version 1.7).
//
//   LONGER PERIODS   Settings -> "Coupons, periods and invites": lines like "3=5" (3 months, 5% off).
//                    A member can then pay for 3 months at once. An order for 3 months gives
//                    3 x the days of one payment when it is approved.
//   COUPON CODES     the owner makes them on the admin page: a code, a percentage, optionally a
//                    last day, how often in total, how often per member, which kinds of plan, and
//                    "first order only". The member types the code when ordering or renewing.
//   INVITES          every member has a link (/register?ref=CODE). When someone who came through
//                    it makes their first server, the inviter gets extra days on a server of
//                    theirs. No server to put them on: the days wait and go onto the next one.
//   CUSTOMER ROLE    with a Discord role ID in the settings, a member whose paid order is approved
//                    gets that role in the Discord server (their Discord account must be connected),
//                    and loses it again when nothing paid is left.
//
// Nothing in here takes money or talks to a payment company. A discount only changes the amount
// an order shows; paying is in OrionHostingPay.php.

use App\Exceptions\DisplayException;
use App\Models\Server;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;

final class OrionHostingDeals
{
    public const COUPONS = 'orion_hosting_coupons';

    /** Who came through whose link: one row per invited member. */
    public const INVITES = 'orion_hosting_invites';

    /** Reward days that had no server to go onto yet. */
    public const CREDIT = 'orion_hosting_credit';

    /** Members who were given the customer role in Discord. */
    public const ROLES = 'orion_hosting_roles';

    /** A link only counts for accounts made this many days ago at most. */
    public const FRESH_DAYS = 30;

    /** Makes the tables and columns (called from OrionHosting::ready()). */
    public static function ready(): void
    {
        if (! Schema::hasTable(self::COUPONS)) {
            Schema::create(self::COUPONS, function (Blueprint $t): void {
                $t->increments('id');
                $t->string('code', 40)->unique();
                $t->unsignedTinyInteger('percent');
                $t->string('kinds', 40)->default('');           // '' = every kind, or "minecraft,bot,vps"
                $t->unsignedInteger('max_uses')->default(0);     // 0 = no limit
                $t->unsignedInteger('per_user')->default(1);     // 0 = no limit
                $t->boolean('first_only')->default(false);
                $t->boolean('active')->default(true);
                $t->timestamp('ends_at')->nullable();
                $t->string('note', 120)->default('');
                $t->timestamp('created_at')->nullable();
            });
        }
        if (! Schema::hasTable(self::INVITES)) {
            Schema::create(self::INVITES, function (Blueprint $t): void {
                $t->increments('id');
                $t->unsignedInteger('inviter_id')->index();
                $t->unsignedInteger('invited_id')->unique();
                $t->timestamp('created_at')->nullable();
                $t->timestamp('counted_at')->nullable();
                $t->unsignedInteger('days')->default(0);         // what the inviter got
                $t->string('result', 60)->default('');
            });
        }
        if (! Schema::hasTable(self::CREDIT)) {
            Schema::create(self::CREDIT, function (Blueprint $t): void {
                $t->unsignedInteger('user_id')->primary();
                $t->unsignedInteger('days')->default(0);
            });
        }
        if (! Schema::hasTable(self::ROLES)) {
            Schema::create(self::ROLES, function (Blueprint $t): void {
                $t->unsignedInteger('user_id')->primary();
                $t->string('discord_id', 30);
                $t->string('role_id', 30);
                $t->timestamp('created_at')->nullable();
            });
        }
        Schema::table(OrionHosting::ORDERS, function (Blueprint $t): void {
            if (! Schema::hasColumn(OrionHosting::ORDERS, 'months')) {
                $t->unsignedTinyInteger('months')->default(1);
            }
            if (! Schema::hasColumn(OrionHosting::ORDERS, 'coupon')) {
                $t->string('coupon', 40)->default('');
            }
            if (! Schema::hasColumn(OrionHosting::ORDERS, 'full_price')) {
                $t->decimal('full_price', 10, 2)->default(0);
            }
        });
    }

    // ------------------------------------------------------------------ longer periods and coupon codes

    /** The periods a member can pay for, as [months => percent off]. One month is always there. */
    public static function periods(): array
    {
        $out = [1 => 0];
        foreach (preg_split('/[\r\n,;]+/', OrionHosting::setting('periods')) ?: [] as $line) {
            if (preg_match('/^\s*(\d{1,2})\s*[=:]\s*(\d{1,2})\s*%?\s*$/', $line, $m)) {
                $months = (int) $m[1];
                if ($months >= 2 && $months <= 24) {
                    $out[$months] = min(90, (int) $m[2]);
                }
            }
        }
        ksort($out);

        return $out;
    }

    /** "1 month", "3 months". */
    public static function monthsText(int $months): string
    {
        return $months === 1 ? '1 month' : $months.' months';
    }

    /** What the member picked on the form: how many months, and a code. */
    public static function fromRequest(Request $request): array
    {
        return ['months' => (int) $request->input('months', 1), 'coupon' => mb_substr(trim((string) $request->input('code', '')), 0, 40)];
    }

    /** Looks a code up and checks that this member may use it on this plan. Says why when not. */
    public static function coupon(string $code, User $user, object $plan): object
    {
        $row = DB::table(self::COUPONS)->where('code', strtoupper(trim($code)))->first();
        if ($row === null || ! $row->active) {
            throw new DisplayException('That code is not valid.');
        }
        if ($row->ends_at !== null && Carbon::parse($row->ends_at)->isPast()) {
            throw new DisplayException('That code has ended.');
        }
        $kind = in_array($plan->kind ?? '', ['bot', 'vps'], true) ? $plan->kind : 'minecraft';
        if ($row->kinds !== '' && ! in_array($kind, explode(',', $row->kinds), true)) {
            throw new DisplayException('That code is not for this kind of plan.');
        }
        if ((float) ($plan->price ?? 0) <= 0) {
            throw new DisplayException('A free plan needs no code.');
        }
        $uses = fn () => DB::table(OrionHosting::ORDERS)->where('coupon', $row->code)->whereIn('status', ['pending', 'done']);
        if ((int) $row->max_uses > 0 && $uses()->count() >= (int) $row->max_uses) {
            throw new DisplayException('That code has been used up.');
        }
        if ((int) $row->per_user > 0 && $uses()->where('user_id', $user->id)->count() >= (int) $row->per_user) {
            throw new DisplayException('You have already used that code.');
        }
        if ($row->first_only && DB::table(OrionHosting::ORDERS)->where('user_id', $user->id)->where('status', 'done')->exists()) {
            throw new DisplayException('That code is for a first order only.');
        }

        return $row;
    }

    /**
     * What an order costs. $currency is 'INR' or 'USD' (what the visitor or the server is billed in).
     * Returns amount (to pay), full (without any discount), months, coupon (the code that counted, or ''),
     * lines (what was taken off, in words). A code that cannot be used stops it with the reason.
     */
    public static function quote(User $user, object $plan, ?string $currency, int $months, string $code): array
    {
        $periods = self::periods();
        if (! isset($periods[$months])) {
            $months = 1;
        }
        $money = OrionHosting::currencyOf($plan, $currency);
        $full = round(OrionHosting::priceOf($plan, $currency) * $months, 2);
        $amount = $full;
        $lines = [];
        if ($periods[$months] > 0 && $full > 0) {
            $amount = $amount * (100 - $periods[$months]) / 100;
            $lines[] = self::monthsText($months).' at once: '.$periods[$months].'% off';
        }
        $coupon = '';
        if (trim($code) !== '') {
            $row = self::coupon($code, $user, $plan);
            $amount = $amount * (100 - (int) $row->percent) / 100;
            $coupon = (string) $row->code;
            $lines[] = 'Code '.$row->code.': '.(int) $row->percent.'% off';
        }
        // rupees are whole, dollars have cents
        $amount = $money === 'USD' ? round($amount, 2) : (float) round($amount);

        return ['amount' => max(0.0, $amount), 'full' => $full, 'months' => $months, 'coupon' => $coupon, 'lines' => $lines, 'currency' => $money];
    }

    /** "What would this cost?" for the order form on My servers. */
    public static function quoteFor(Request $request): JsonResponse
    {
        OrionHosting::ready();
        OrionHosting::enter($request);
        $user = $request->user();
        // its own, wider limit: the page asks while the member picks a period or types a code
        $key = 'orion-hosting:quote:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 40)) {
            throw new DisplayException('That was a lot of tries. Please wait a few minutes and try again.');
        }
        RateLimiter::hit($key, 600);
        $plan = OrionHosting::plan((int) $request->input('plan'));
        if ($plan === null) {
            throw new DisplayException('That plan does not exist any more. Reload the page and pick again.');
        }
        $plan = OrionHosting::sized($plan, OrionHosting::specFrom($request));      // "pick your size": the size on the sliders
        $currency = OrionHosting::currency();
        // a server that is renewed or upgraded keeps the currency it was bought in
        $identifier = (string) $request->input('server', '');
        if (preg_match('/^[a-z0-9]{8}$/', $identifier)) {
            $server = Server::query()->where('uuidShort', $identifier)->where('owner_id', $user->id)->first();
            $row = $server ? DB::table(OrionHosting::SERVERS)->where('server_id', $server->id)->first() : null;
            if ($row !== null && (float) $row->price > 0) {
                $currency = (string) $row->currency;
            }
        }
        $deal = self::quote($user, $plan, $currency, (int) $request->input('months', 1), (string) $request->input('code', ''));

        return new JsonResponse([
            'amount' => OrionHosting::money($deal['amount'], $deal['currency']),
            'full' => OrionHosting::money($deal['full'], $deal['currency']),
            'saved' => $deal['amount'] < $deal['full'],
            'months' => $deal['months'],
            'days' => OrionHosting::days('paid_days') * $deal['months'],
            'coupon' => $deal['coupon'],
            'lines' => $deal['lines'],
        ]);
    }

    /** How many days an approved order gives. */
    public static function daysOf(object $order): int
    {
        return OrionHosting::days('paid_days') * max(1, (int) ($order->months ?? 1));
    }

    /** A few words about an order's period and code, for lists: " · 3 months · code WELCOME (full price ₹297)". */
    public static function orderNote(object $order): string
    {
        $months = max(1, (int) ($order->months ?? 1));
        $bits = [];
        if ($months > 1) {
            $bits[] = self::monthsText($months);
        }
        if ((string) ($order->coupon ?? '') !== '') {
            $bits[] = 'code '.$order->coupon;
        }
        if ((float) ($order->full_price ?? 0) > (float) $order->price) {
            $bits[] = 'full price '.OrionHosting::money((float) $order->full_price, (string) $order->currency);
        }

        return $bits === [] ? '' : ' · '.implode(' · ', $bits);
    }

    /** After the owner approved a paid order: the invite reward and the Discord role. Never stops the approval. */
    public static function orderDone(object $order, User $user): void
    {
        try {
            self::count($user, true);
        } catch (\Throwable $e) {
            Log::warning('orion-hosting: invite reward failed: '.$e->getMessage());
        }
        try {
            self::role($user, true);
        } catch (\Throwable $e) {
            Log::warning('orion-hosting: customer role failed: '.$e->getMessage());
        }
    }

    // ------------------------------------------------------------------ invites

    /** A member's invite code. It is worked out from the member's number, so there is nothing to store. */
    public static function codeOf(int $userId): string
    {
        return strtoupper(base_convert((string) ($userId * 7919 + 100003), 10, 36));
    }

    /** The member a code belongs to, or 0. */
    public static function userOf(string $code): int
    {
        if (! preg_match('/^[A-Za-z0-9]{4,12}$/', $code)) {
            return 0;
        }
        $n = (int) base_convert(strtolower($code), 36, 10) - 100003;

        return $n > 0 && $n % 7919 === 0 ? intdiv($n, 7919) : 0;
    }

    /**
     * A member opened My servers with an invite code in their browser: write down who invited them.
     * Only for a new account (made in the last 30 days) that has no server or approved order yet,
     * and only once.
     */
    public static function claim(User $user, string $code): void
    {
        if (! OrionHosting::on('invite_on')) {
            return;
        }
        $inviter = self::userOf($code);
        if ($inviter === 0 || $inviter === (int) $user->id || ! User::query()->where('id', $inviter)->exists()) {
            return;
        }
        if ($user->created_at === null || Carbon::parse($user->created_at)->lt(now()->subDays(self::FRESH_DAYS))) {
            return;
        }
        if (DB::table(self::INVITES)->where('invited_id', $user->id)->exists()
            || DB::table(OrionHosting::SERVERS)->where('user_id', $user->id)->exists()
            || DB::table(OrionHosting::ORDERS)->where('user_id', $user->id)->where('status', 'done')->exists()) {
            return;
        }
        // two members cannot invite each other
        if (DB::table(self::INVITES)->where('inviter_id', $user->id)->where('invited_id', $inviter)->exists()) {
            return;
        }
        DB::table(self::INVITES)->insertOrIgnore(['inviter_id' => $inviter, 'invited_id' => $user->id, 'created_at' => now()]);
    }

    /**
     * The invited member made their first server ($paid = through an approved paid order).
     * The inviter gets their days, once. With the setting on "paid", a free server does not count.
     */
    public static function count(User $invited, bool $paid): void
    {
        if (! OrionHosting::on('invite_on')) {
            return;
        }
        $row = DB::table(self::INVITES)->where('invited_id', $invited->id)->whereNull('counted_at')->first();
        if ($row === null || (OrionHosting::setting('invite_counts') === 'paid' && ! $paid)) {
            return;
        }
        $done = fn (int $days, string $result) => DB::table(self::INVITES)->where('id', $row->id)->whereNull('counted_at')
            ->update(['counted_at' => now(), 'days' => $days, 'result' => $result]);
        $inviter = User::query()->find((int) $row->inviter_id);
        if ($inviter === null) {
            $done(0, 'inviter gone');

            return;
        }
        $max = max(0, (int) OrionHosting::setting('invite_max'));
        $recent = DB::table(self::INVITES)->where('inviter_id', $inviter->id)->where('days', '>', 0)->where('counted_at', '>', now()->subDays(30))->count();
        if ($max > 0 && $recent >= $max) {
            $done(0, 'limit of '.$max.' in 30 days reached');

            return;
        }
        $days = max(1, min(365, (int) OrionHosting::setting('invite_days')));
        if (! $done($days, 'rewarded')) {
            return;       // another request was faster
        }
        $on = self::give($inviter, $days);
        OrionHosting::mail($inviter, 'Your invite worked: +'.$days.' days', [
            '**'.$invited->username.'** joined through your link and made a server.',
            $on !== ''
                ? 'You got **'.$days.' extra days** on your server **'.$on.'**.'
                : 'You got **'.$days.' extra days**. You have no server with an end date right now, so they wait and are added to your next one.',
        ], 'Open my servers', url('/my-servers'));
        OrionHosting::tellOwner('**Invite**: '.$inviter->username.' invited '.$invited->username.' and got '.$days.' extra days'.($on !== '' ? ' on "'.$on.'"' : ' (waiting for their next server)').'.');
    }

    /** Puts extra days on the member's server that ends first. Returns its name, or '' when the days had to wait. */
    public static function give(User $user, int $days): string
    {
        $row = DB::table(OrionHosting::SERVERS)->where('user_id', $user->id)->whereNotNull('paid_until')->where('stage', '<', 2)->orderBy('paid_until')->first();
        $server = $row ? Server::query()->find($row->server_id) : null;
        if ($row === null || $server === null) {
            $have = (int) DB::table(self::CREDIT)->where('user_id', $user->id)->value('days');
            DB::table(self::CREDIT)->updateOrInsert(['user_id' => $user->id], ['days' => $have + $days]);

            return '';
        }
        $from = Carbon::parse($row->paid_until)->isFuture() ? Carbon::parse($row->paid_until) : now();
        OrionHosting::setUntil($server, $from->copy()->addDays($days));

        return (string) $server->name;
    }

    /** A server was just made for this member: days that were waiting go onto it. */
    public static function useCredit(User $user, Server $server): void
    {
        $days = (int) DB::table(self::CREDIT)->where('user_id', $user->id)->value('days');
        $row = DB::table(OrionHosting::SERVERS)->where('server_id', $server->id)->first();
        if ($days <= 0 || $row === null || $row->paid_until === null) {
            return;
        }
        if (DB::table(self::CREDIT)->where('user_id', $user->id)->where('days', $days)->delete()) {
            OrionHosting::setUntil($server, Carbon::parse($row->paid_until)->addDays($days));
        }
    }

    /** The invite box on My servers, or null when invites are switched off. */
    public static function inviteInfo(User $user): ?array
    {
        if (! OrionHosting::on('invite_on')) {
            return null;
        }
        $days = max(1, min(365, (int) OrionHosting::setting('invite_days')));
        $rows = DB::table(self::INVITES)->where('inviter_id', $user->id)->get();

        return [
            'link' => url('/register').'?ref='.self::codeOf((int) $user->id),
            'days' => $days,
            'joined' => $rows->count(),
            'counted' => $rows->where('days', '>', 0)->count(),
            'waiting' => (int) DB::table(self::CREDIT)->where('user_id', $user->id)->value('days'),
            'text' => str_replace(['{days}', '{what}'], [(string) $days, OrionHosting::setting('invite_counts') === 'paid' ? 'pay for their first server' : 'make their first server'], OrionHosting::setting('invite_text')),
        ];
    }

    // ------------------------------------------------------------------ the customer role in Discord

    /** [bot token, Discord server ID, role ID], or null when the role is not set up. The token is the one of the "join our Discord" add-on. */
    private static function discord(): ?array
    {
        $role = trim(OrionHosting::setting('customer_role'));
        if (! preg_match('/^\d{15,22}$/', $role)) {
            return null;
        }
        $conf = json_decode((string) @file_get_contents(base_path('var/orion-discord.json')), true);
        $token = trim((string) ($conf['bot_token'] ?? ''));
        $guild = trim((string) ($conf['guild_id'] ?? ''));

        return $token !== '' && preg_match('/^\d{15,22}$/', $guild) ? [$token, $guild, $role] : null;
    }

    /** Gives or takes the customer role. Does nothing when it is not set up or the member has no Discord connected. */
    public static function role(User $user, bool $give): void
    {
        $conf = self::discord();
        $had = DB::table(self::ROLES)->where('user_id', $user->id)->first();
        if ($give) {
            $discordId = (string) DB::table('social_logins')->where('user_id', $user->id)->where('provider', 'discord')->value('provider_user_id');
            if ($conf === null || ! preg_match('/^\d{15,22}$/', $discordId) || ($had !== null && $had->role_id === $conf[2] && $had->discord_id === $discordId)) {
                return;
            }
            [$token, $guild, $role] = $conf;
            $r = Http::withHeaders(['Authorization' => 'Bot '.$token, 'X-Audit-Log-Reason' => 'Paid server at '.config('app.name')])->timeout(10)
                ->put('https://discord.com/api/v10/guilds/'.$guild.'/members/'.$discordId.'/roles/'.$role);
            if ($r->successful()) {
                DB::table(self::ROLES)->updateOrInsert(['user_id' => $user->id], ['discord_id' => $discordId, 'role_id' => $role, 'created_at' => now()]);
            } else {
                // 404 = not in the Discord server, 403 = the bot may not give that role
                Log::warning('orion-hosting: customer role for '.$user->username.' was not given (Discord answered '.$r->status().').');
                if ($r->status() === 403 && Cache::add('orion-hosting:role-403', 1, 86400)) {
                    OrionHosting::tellOwner('**Customer role**: Discord refused to give the role. The bot needs "Manage Roles", and its own role has to be ABOVE the customer role in the role list.');
                }
            }

            return;
        }
        if ($had === null) {
            return;
        }
        if ($conf !== null) {
            Http::withHeaders(['Authorization' => 'Bot '.$conf[0], 'X-Audit-Log-Reason' => 'No paid server left'])->timeout(10)
                ->delete('https://discord.com/api/v10/guilds/'.$conf[1].'/members/'.$had->discord_id.'/roles/'.$had->role_id);
        }
        DB::table(self::ROLES)->where('user_id', $user->id)->delete();
    }

    /** Does this member have anything paid that is still running (a server or a VPS)? */
    public static function paying(int $userId): bool
    {
        return DB::table(OrionHosting::SERVERS)->where('user_id', $userId)->where('price', '>', 0)->where('stage', '<', 2)->exists()
            || DB::table(OrionHostingVps::TABLE)->where('user_id', $userId)->where('stage', '<', 2)->exists();
    }

    /** Once an hour (from the renew check): the role is taken from members with nothing paid left. */
    public static function sweepRoles(): void
    {
        if (! Schema::hasTable(self::ROLES) || ! Cache::add('orion-hosting:roles-swept', 1, 3600)) {
            return;
        }
        foreach (DB::table(self::ROLES)->get() as $row) {
            if (self::paying((int) $row->user_id)) {
                continue;
            }
            $user = User::query()->find((int) $row->user_id);
            if ($user === null) {
                DB::table(self::ROLES)->where('user_id', $row->user_id)->delete();

                continue;
            }
            try {
                self::role($user, false);
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: could not take the customer role from '.$user->username.': '.$e->getMessage());
            }
        }
    }
}
