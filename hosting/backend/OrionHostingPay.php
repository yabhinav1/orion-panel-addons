<?php

use App\Exceptions\DisplayException;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Orion Hosting: paying an order online (version 2.0), through two payment companies.
 *
 *   Razorpay     UPI, cards, netbanking; only for orders in rupees. The member pays in Razorpay's
 *                window on "My servers"; the panel checks the payment with Razorpay itself before it
 *                counts, and a check every few minutes catches payments whose window was closed early.
 *   NOWPayments  crypto (the member picks the coin on NOWPayments' page); orders in rupees or dollars.
 *                NOWPayments tells the panel at /extensions/orion-hosting/pay/nowpayments (signed),
 *                and the panel asks NOWPayments again before it counts.
 *
 * A paid order is approved by itself, exactly as the owner's "Approve" button does it
 * (OrionHostingAdmin::approveOrder): server made, renewed or upgraded, receipt mailed. If that
 * cannot be done (no room, plan gone), the order stays waiting with the payment written on it and
 * the owner gets a Discord line to finish it by hand.
 *
 * The keys are settings (rzp_key_id, rzp_key_secret, np_api_key, np_ipn_secret), put in from
 * the panel's command line; no page ever shows them.
 */
final class OrionHostingPay
{
    private const RZP = 'https://api.razorpay.com/v1';

    private const NP = 'https://api.nowpayments.io/v1';

    /** The order columns this needs (called from OrionHosting::ready). */
    public static function ready(): void
    {
        Schema::table(OrionHosting::ORDERS, function (Blueprint $t): void {
            if (! Schema::hasColumn(OrionHosting::ORDERS, 'gateway')) {
                $t->string('gateway', 20)->default('');          // razorpay | nowpayments: the last one started
            }
            if (! Schema::hasColumn(OrionHosting::ORDERS, 'gateway_ref')) {
                $t->string('gateway_ref', 80)->default('');      // Razorpay order id / NOWPayments invoice id
            }
            if (! Schema::hasColumn(OrionHosting::ORDERS, 'gateway_pay')) {
                $t->string('gateway_pay', 80)->default('');      // NOWPayments payment id, once known
            }
            if (! Schema::hasColumn(OrionHosting::ORDERS, 'paid_at')) {
                $t->timestamp('paid_at')->nullable();
            }
        });
    }

    // ------------------------------------------------------------------ which ways are on

    public static function razorpayOn(): bool
    {
        return OrionHosting::on('pay_razorpay') && preg_match('/^rzp_(live|test)_\w+$/', OrionHosting::setting('rzp_key_id'))
            && strlen(OrionHosting::setting('rzp_key_secret')) >= 10;
    }

    public static function cryptoOn(): bool
    {
        return OrionHosting::on('pay_crypto') && strlen(OrionHosting::setting('np_api_key')) >= 10
            && strlen(OrionHosting::setting('np_ipn_secret')) >= 10;
    }

    /** For an order's pay box: which online buttons it gets. */
    public static function online(string $currency): array
    {
        return [
            'razorpay' => $currency === 'INR' && self::razorpayOn(),
            'crypto' => in_array($currency, ['INR', 'USD'], true) && self::cryptoOn(),
        ];
    }

    /** The address NOWPayments calls back. The free name by default, so it keeps working whatever happens to the other one. */
    private static function site(): string
    {
        $site = rtrim(OrionHosting::setting('pay_site'), '/');

        return str_starts_with($site, 'https://') ? $site : rtrim(url('/'), '/');
    }

    private static function myOrder(Request $request, int $id): object
    {
        $order = DB::table(OrionHosting::ORDERS)->where('id', $id)->where('user_id', $request->user()->id)->first();
        if ($order === null || $order->status !== 'pending') {
            throw new DisplayException('That order is no longer waiting for payment.');
        }
        if ((float) $order->price <= 0) {
            throw new DisplayException('This one is free: there is nothing to pay. We answer it by mail.');
        }
        if ($order->pay_ref !== '' && $order->paid_at !== null) {
            throw new DisplayException('This order is already paid. We are finishing it.');
        }

        return $order;
    }

    private static function limit(Request $request): void
    {
        $key = 'orion-hosting:pay:'.$request->user()->id;
        $tries = (int) \Illuminate\Support\Facades\Cache::get($key, 0);
        if ($tries >= 15) {
            throw new DisplayException('Too many payment tries. Wait a few minutes and try again.');
        }
        \Illuminate\Support\Facades\Cache::put($key, $tries + 1, 600);
    }

    // ------------------------------------------------------------------ Razorpay

    private static function rzp(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withBasicAuth(OrionHosting::setting('rzp_key_id'), OrionHosting::setting('rzp_key_secret'))->timeout(15)->acceptJson();
    }

    /** "Pay now" (UPI / card): makes (or reuses) a Razorpay order for this order and hands the browser what Checkout needs. */
    public static function razorpay(Request $request, int $id): JsonResponse
    {
        OrionHosting::ready();
        self::limit($request);
        $order = self::myOrder($request, $id);
        if ($order->currency !== 'INR' || ! self::razorpayOn()) {
            throw new DisplayException('Paying this order with UPI or card is not possible. Use another way shown on the order.');
        }
        $paise = (int) round((float) $order->price * 100);
        if ($paise < 100) {
            throw new DisplayException('This amount is too small to pay online.');
        }
        $rzpOrder = $order->gateway === 'razorpay' && str_starts_with($order->gateway_ref, 'order_') ? $order->gateway_ref : '';
        if ($rzpOrder !== '') {
            // an earlier try: reuse it unless the price changed or it was already paid
            $old = self::rzp()->get(self::RZP.'/orders/'.$rzpOrder);
            if (! $old->ok() || (int) $old->json('amount') !== $paise) {
                $rzpOrder = '';
            } elseif ($old->json('status') === 'paid') {
                self::sweepOne($order);
                throw new DisplayException('This order is already paid. Reload the page in a minute.');
            }
        }
        if ($rzpOrder === '') {
            $made = self::rzp()->post(self::RZP.'/orders', [
                'amount' => $paise,
                'currency' => 'INR',
                'receipt' => 'orion-'.$order->id,
                'notes' => ['orion_order' => (string) $order->id, 'plan' => mb_substr((string) $order->plan_name, 0, 60)],
            ]);
            if (! $made->ok() || ! str_starts_with((string) $made->json('id'), 'order_')) {
                Log::warning('orion-hosting pay: razorpay order failed: '.$made->status().' '.mb_substr($made->body(), 0, 200));
                throw new DisplayException('The payment could not be started. Try again in a minute.');
            }
            $rzpOrder = (string) $made->json('id');
            DB::table(OrionHosting::ORDERS)->where('id', $order->id)->update(['gateway' => 'razorpay', 'gateway_ref' => $rzpOrder, 'updated_at' => now()]);
        }
        $user = $request->user();

        return new JsonResponse([
            'key' => OrionHosting::setting('rzp_key_id'),
            'order_id' => $rzpOrder,
            'amount' => $paise,
            'currency' => 'INR',
            'name' => (string) config('app.name'),
            'description' => 'Order #'.$order->id.': '.$order->plan_name,
            'prefill' => ['email' => str_ends_with(strtolower((string) $user->email), '.invalid') ? '' : (string) $user->email],
        ]);
    }

    /** Razorpay's window said "paid": check it with Razorpay itself, then finish the order. */
    public static function razorpayDone(Request $request, int $id): JsonResponse
    {
        OrionHosting::ready();
        $order = DB::table(OrionHosting::ORDERS)->where('id', $id)->where('user_id', $request->user()->id)->first();
        if ($order === null || $order->gateway !== 'razorpay') {
            throw new DisplayException('That order was not found.');
        }
        $rzpOrder = (string) $request->input('razorpay_order_id');
        $payment = (string) $request->input('razorpay_payment_id');
        $signature = (string) $request->input('razorpay_signature');
        $expected = hash_hmac('sha256', $rzpOrder.'|'.$payment, OrionHosting::setting('rzp_key_secret'));
        if ($rzpOrder !== $order->gateway_ref || ! preg_match('/^pay_\w+$/', $payment) || ! hash_equals($expected, $signature)) {
            throw new DisplayException('That payment could not be checked. If money was taken, it is matched by itself within a few minutes; if not, open a ticket.');
        }
        $said = self::checkRazorpayPayment($order, $payment);

        return new JsonResponse(['done' => $said]);
    }

    /** Asks Razorpay about one payment; captures it if only authorised; counts it when it is captured for the full amount. */
    private static function checkRazorpayPayment(object $order, string $payment): string
    {
        $p = self::rzp()->get(self::RZP.'/payments/'.$payment);
        if (! $p->ok()) {
            return 'waiting';
        }
        $paise = (int) round((float) $order->price * 100);
        if ((string) $p->json('order_id') !== $order->gateway_ref || (string) $p->json('currency') !== 'INR' || (int) $p->json('amount') < $paise) {
            Log::warning('orion-hosting pay: razorpay payment '.$payment.' does not fit order '.$order->id);

            return 'waiting';
        }
        $status = (string) $p->json('status');
        if ($status === 'authorized') {
            $c = self::rzp()->post(self::RZP.'/payments/'.$payment.'/capture', ['amount' => (int) $p->json('amount'), 'currency' => 'INR']);
            $status = $c->ok() ? (string) $c->json('status') : $status;
        }
        if ($status !== 'captured') {
            return 'waiting';
        }

        return self::settle((int) $order->id, 'Razorpay', $payment, OrionHosting::money((int) $p->json('amount') / 100, 'INR'));
    }

    // ------------------------------------------------------------------ NOWPayments (crypto)

    private static function np(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withHeaders(['x-api-key' => OrionHosting::setting('np_api_key')])->timeout(15)->acceptJson();
    }

    /** "Pay with crypto": makes a NOWPayments invoice for this order; the browser goes there to pay. */
    public static function crypto(Request $request, int $id): JsonResponse
    {
        OrionHosting::ready();
        self::limit($request);
        $order = self::myOrder($request, $id);
        if (! self::online((string) $order->currency)['crypto']) {
            throw new DisplayException('Paying this order with crypto is not possible. Use another way shown on the order.');
        }
        $back = rtrim(url('/'), '/');
        $made = self::np()->post(self::NP.'/invoice', [
            'price_amount' => (float) $order->price,
            'price_currency' => strtolower((string) $order->currency),
            'order_id' => 'orion-'.$order->id,
            'order_description' => 'Order #'.$order->id.': '.$order->plan_name,
            'ipn_callback_url' => self::site().'/extensions/orion-hosting/pay/nowpayments',
            'success_url' => $back.'/my-servers?paid='.$order->id,
            'cancel_url' => $back.'/my-servers',
        ]);
        $url = (string) $made->json('invoice_url');
        if (! $made->ok() || ! str_starts_with($url, 'https://nowpayments.io/')) {
            Log::warning('orion-hosting pay: nowpayments invoice failed: '.$made->status().' '.mb_substr($made->body(), 0, 200));
            throw new DisplayException('The crypto payment could not be started. Try again in a minute.');
        }
        DB::table(OrionHosting::ORDERS)->where('id', $order->id)->update(['gateway' => 'nowpayments', 'gateway_ref' => (string) $made->json('id'), 'updated_at' => now()]);

        return new JsonResponse(['url' => $url]);
    }

    /** NOWPayments tells us about a payment (POST, signed with the IPN secret). Always asks NOWPayments again before counting it. */
    public static function nowpayments(Request $request): JsonResponse
    {
        OrionHosting::ready();
        $raw = (string) $request->getContent();
        $body = json_decode($raw, true);
        $secret = OrionHosting::setting('np_ipn_secret');
        if (! is_array($body) || strlen($secret) < 10) {
            return new JsonResponse(['error' => 'bad'], 400);
        }
        $sorted = function ($v) use (&$sorted) {
            if (is_array($v)) {
                if (! array_is_list($v)) {
                    ksort($v, SORT_STRING);
                }

                return array_map($sorted, $v);
            }

            return $v;
        };
        $given = strtolower((string) $request->header('x-nowpayments-sig'));
        $ok = false;
        foreach ([json_encode($sorted($body), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $raw] as $data) {
            if ($given !== '' && is_string($data) && hash_equals(hash_hmac('sha512', $data, $secret), $given)) {
                $ok = true;
            }
        }
        if (! $ok) {
            Log::warning('orion-hosting pay: a NOWPayments call with a wrong signature was ignored');

            return new JsonResponse(['error' => 'signature'], 401);
        }
        if (! preg_match('/^orion-(\d+)$/', (string) ($body['order_id'] ?? ''), $m) || ! preg_match('/^\d{4,20}$/', (string) ($body['payment_id'] ?? ''))) {
            return new JsonResponse(['ok' => true, 'ignored' => 'not ours']);
        }
        $order = DB::table(OrionHosting::ORDERS)->where('id', (int) $m[1])->first();
        if ($order === null) {
            return new JsonResponse(['ok' => true, 'ignored' => 'no order']);
        }
        if ($order->gateway_pay === '' || $order->gateway_pay !== (string) $body['payment_id']) {
            DB::table(OrionHosting::ORDERS)->where('id', $order->id)->update(['gateway_pay' => (string) $body['payment_id']]);
            $order->gateway_pay = (string) $body['payment_id'];
        }

        return new JsonResponse(['ok' => true, 'result' => self::checkCryptoPayment($order)]);
    }

    /** Asks NOWPayments about the order's payment; counts it once it is finished for the full price. */
    private static function checkCryptoPayment(object $order): string
    {
        $p = self::np()->get(self::NP.'/payment/'.$order->gateway_pay);
        if (! $p->ok()) {
            return 'waiting';
        }
        if ((string) $p->json('order_id') !== 'orion-'.$order->id
            || strtolower((string) $p->json('price_currency')) !== strtolower((string) $order->currency)
            || (float) $p->json('price_amount') + 0.009 < (float) $order->price) {
            Log::warning('orion-hosting pay: crypto payment '.$order->gateway_pay.' does not fit order '.$order->id);

            return 'waiting';
        }
        $status = (string) $p->json('payment_status');
        if ($status === 'partially_paid' && ! \Illuminate\Support\Facades\Cache::has('orion-hosting:partly:'.$order->id)) {
            \Illuminate\Support\Facades\Cache::put('orion-hosting:partly:'.$order->id, 1, 86400);
            OrionHosting::tellOwner('Order #'.$order->id.': the member sent too little crypto (NOWPayments payment '.$order->gateway_pay.', "partially paid"). Sort it out with them, or approve by hand.');
        }
        if ($status !== 'finished') {
            return $status === '' ? 'waiting' : $status;
        }

        return self::settle((int) $order->id, 'crypto', (string) $order->gateway_pay, strtoupper((string) $p->json('pay_currency')).' '.$p->json('actually_paid'));
    }

    // ------------------------------------------------------------------ the end of every payment

    /** A payment was confirmed by Razorpay or NOWPayments themselves: approve the order (once). */
    private static function settle(int $id, string $how, string $ref, string $paid): string
    {
        return OrionHosting::oneAtATime(function () use ($id, $how, $ref, $paid) {
            $order = DB::table(OrionHosting::ORDERS)->where('id', $id)->first();
            if ($order === null) {
                return 'gone';
            }
            $line = $how.' '.$ref;
            if ($order->status === 'done') {
                if (! str_contains((string) $order->pay_ref, $ref)) {
                    OrionHosting::tellOwner('**Order #'.$id.' was paid twice**: '.$line.' ('.$paid.') came in after the order was already done. Refund that payment in '.($how === 'Razorpay' ? 'Razorpay' : 'NOWPayments').'.');
                }

                return 'done';
            }
            if ($order->status !== 'pending') {
                if (! \Illuminate\Support\Facades\Cache::has('orion-hosting:late:'.$ref)) {
                    \Illuminate\Support\Facades\Cache::put('orion-hosting:late:'.$ref, 1, 30 * 86400);
                    OrionHosting::tellOwner('**Order #'.$id.' was paid after it was '.$order->status.'**: '.$line.' ('.$paid.'). Make the server by hand (Admin -> Hosting -> Give) or refund the payment.');
                }

                return 'late';
            }
            DB::table(OrionHosting::ORDERS)->where('id', $id)->update(['pay_ref' => mb_substr($line, 0, 120), 'paid_at' => now(), 'updated_at' => now()]);
            try {
                $said = OrionHostingAdmin::approveOrder($id, 'Paid online ('.$how.').');
                OrionHosting::tellOwner('Order #'.$id.' paid with '.$how.' ('.$paid.') and finished by itself. '.$said);

                return 'done';
            } catch (\Throwable $e) {
                Log::warning('orion-hosting pay: order '.$id.' paid but not finished: '.$e->getMessage());
                OrionHosting::tellOwner('**Order #'.$id.' is PAID** ('.$line.', '.$paid.') but could not be finished by itself: '.$e->getMessage().' Finish it under Admin -> Hosting (Approve), or refund.');
                if (($user = User::query()->find($order->user_id)) !== null) {
                    OrionHosting::mail($user, 'Payment received for order #'.$id, [
                        'Thank you. We got your payment for order #'.$id.' ('.$order->plan_name.').',
                        '**Payment:** '.$line.'  ',
                        'Your server needs a moment more: we finish it by hand and mail you as soon as it is ready.',
                    ], 'Open my orders', url('/my-servers'));
                }

                return 'paid';
            }
        });
    }

    /** Every few minutes: payments whose window was closed early, or whose notice did not arrive. */
    public static function sweep(): void
    {
        OrionHosting::ready();
        $orders = DB::table(OrionHosting::ORDERS)->where('status', 'pending')->whereIn('gateway', ['razorpay', 'nowpayments'])
            ->whereNull('paid_at')->where('updated_at', '>', now()->subDays(4))->orderBy('id')->limit(25)->get();
        foreach ($orders as $order) {
            try {
                self::sweepOne($order);
            } catch (\Throwable $e) {
                Log::warning('orion-hosting pay: check of order '.$order->id.' failed: '.$e->getMessage());
            }
        }
    }

    private static function sweepOne(object $order): void
    {
        if ($order->gateway === 'razorpay' && self::razorpayOn() && str_starts_with($order->gateway_ref, 'order_')) {
            $list = self::rzp()->get(self::RZP.'/orders/'.$order->gateway_ref.'/payments');
            foreach ($list->ok() ? (array) $list->json('items') : [] as $p) {
                if (in_array($p['status'] ?? '', ['captured', 'authorized'], true) && preg_match('/^pay_\w+$/', (string) ($p['id'] ?? ''))) {
                    self::checkRazorpayPayment($order, (string) $p['id']);

                    return;
                }
            }
        }
        if ($order->gateway === 'nowpayments' && self::cryptoOn() && $order->gateway_pay !== '') {
            self::checkCryptoPayment($order);
        }
    }

    /** For the owner's page: are the keys in, and where NOWPayments calls back. */
    public static function adminStatus(): array
    {
        return [
            'razorpay' => strlen(OrionHosting::setting('rzp_key_secret')) >= 10 ? (str_starts_with(OrionHosting::setting('rzp_key_id'), 'rzp_test_') ? 'test keys in' : 'live keys in') : 'no keys',
            'crypto' => strlen(OrionHosting::setting('np_api_key')) >= 10 && strlen(OrionHosting::setting('np_ipn_secret')) >= 10 ? 'keys in' : 'no keys',
            'callback' => self::site().'/extensions/orion-hosting/pay/nowpayments',
        ];
    }
}
