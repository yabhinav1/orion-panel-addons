<?php

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Orion Hosting: the door for the public pages. It sits in front of every normal page request
 * (see hooks/boot.php) and only acts on these addresses:
 *
 *   /home, /status, /rules, /privacy, /contact   answered here, no login needed
 *   /login, /register           the website's own log in and sign-up pages
 *   /my-servers                 the member's page (its script asks the panel who is logged in)
 *   /create                     the old address of that page: sent on to /my-servers
 *   /s/ID                       a server's public page (online, players, address), when its owner left it on
 *   /log/ID, /log/ID/raw        a log someone shared from a server's Console page (kept 30 days)
 *   /                left alone; only when the panel was about to send a visitor who is not
 *                    logged in to the login page, the home page is shown instead
 *   / and /account   when someone was sent to the panel's own pages from the website to log in
 *                    with Discord or to connect an account (the website leaves a small mark,
 *                    the cookie "orion_site"), they are brought back to /my-servers afterwards
 *
 * If anything in here goes wrong the request simply carries on as if this add-on was not there.
 */
final class OrionHostingGate
{
    public function handle(Request $request, \Closure $next): mixed
    {
        // The sleep helper on each machine asks here (OrionHostingSleep.php). It shows a key; anything else gets "not found".
        if (str_starts_with(trim($request->path(), '/'), 'orion-hosting/sleep/') && $request->isMethod('GET')) {
            try {
                return OrionHostingSleep::api($request, substr(trim($request->path(), '/'), 20));
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: the sleep helper could not be answered: '.$e->getMessage());

                return new \Illuminate\Http\JsonResponse(['error' => 'failed'], 500);
            }
        }
        // The backup helper on each machine (OrionHostingStore.php): the same machine key as the sleep helper.
        if (str_starts_with(trim($request->path(), '/'), 'orion-hosting/store/') && $request->isMethod('GET')) {
            try {
                return OrionHostingStore::api($request, substr(trim($request->path(), '/'), 20));
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: the backup helper could not be answered: '.$e->getMessage());

                return new \Illuminate\Http\JsonResponse(['error' => 'failed'], 500);
            }
        }
        // The cloud helper on the helper server (OrionHostingCloud.php): makes free VPS at Oracle. A key of its own.
        if (str_starts_with(trim($request->path(), '/'), 'orion-hosting/cloud/') && $request->isMethod('GET')) {
            try {
                return OrionHostingCloud::api($request, substr(trim($request->path(), '/'), 20));
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: the cloud helper could not be answered: '.$e->getMessage());

                return new \Illuminate\Http\JsonResponse(['error' => 'failed'], 500);
            }
        }
        // Annie, the Discord bot ("-servers"): a key of its own, anything else gets "not found" (OrionHostingCare.php).
        if (str_starts_with(trim($request->path(), '/'), 'orion-hosting/bot/') && $request->isMethod('GET')) {
            try {
                return OrionHostingCare::bot($request, substr(trim($request->path(), '/'), 18));
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: Annie could not be answered: '.$e->getMessage());

                return new \Illuminate\Http\JsonResponse(['error' => 'failed'], 500);
            }
        }
        // NOWPayments telling us about a crypto payment (signed; OrionHostingPay.php). Answered here, before the
        // page-form check, because NOWPayments cannot carry a form token. backend/routes/web.php gives it its route.
        if (trim($request->path(), '/') === 'extensions/orion-hosting/pay/nowpayments' && $request->isMethod('POST')) {
            try {
                return OrionHostingPay::nowpayments($request);
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: a NOWPayments notice failed: '.$e->getMessage());

                return new \Illuminate\Http\JsonResponse(['error' => 'failed'], 500);
            }
        }
        if (! $request->isMethod('GET') || $request->expectsJson()) {
            return $next($request);
        }
        $path = trim($request->path(), '/');

        // A server's public page (/s/ID): only when its owner left it on.
        if (preg_match('#^s/([a-z0-9]{8})$#', $path, $match)) {
            try {
                $page = OrionHostingPages::server($request, $match[1]);
                if ($page !== null) {
                    return $page;
                }
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: public page failed: '.$e->getMessage());
            }

            return $next($request);
        }

        // A shared log (/log/ID, /log/ID/raw): our own log page (OrionHostingLogs.php).
        if (preg_match('#^log/([A-Za-z0-9]{10})(/raw)?$#', $path, $match)) {
            try {
                return OrionHostingLogs::page($request, $match[1], ($match[2] ?? '') !== '');
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: a shared log could not be shown: '.$e->getMessage());
            }

            return $next($request);
        }

        if ($path === 'create') {
            $query = $request->getQueryString();

            return new RedirectResponse('/my-servers'.($query ? '?'.$query : ''));
        }

        if (in_array($path, ['home', 'status', 'rules', 'privacy', 'contact', 'help', 'login', 'register', 'my-servers'], true)) {
            try {
                $page = match ($path) {
                    'home' => OrionHostingPages::home($request),
                    'status' => OrionHostingPages::status($request),
                    'privacy' => OrionHostingPages::privacy($request),
                    'contact' => OrionHostingPages::contact($request),
                    'help' => OrionHostingPages::help($request),
                    'login' => OrionHostingPages::login($request),
                    'register' => OrionHostingPages::register($request),
                    'my-servers' => OrionHostingPages::mine($request),
                    default => OrionHostingPages::rules($request),
                };
                // Came through a member's invite link (?ref=CODE): remembered for 30 days in this browser.
                // "My servers" hands it in once the visitor has an account (OrionHostingDeals::claim).
                $ref = (string) $request->query('ref', '');
                if (preg_match('/^[A-Za-z0-9]{4,12}$/', $ref)) {
                    $page->headers->setCookie(\Symfony\Component\HttpFoundation\Cookie::create('orion_ref', strtoupper($ref), time() + 30 * 86400, '/', null, null, false, false, 'lax'));
                }

                return $page;
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: page /'.$path.' failed: '.$e->getMessage());

                return $next($request);
            }
        }

        // Back from the panel's own pages to the website (see the note about "orion_site" above).
        if (($path === '' || $path === 'account') && $request->cookies->get('orion_site') !== null) {
            $response = $next($request);
            try {
                $toLogin = $response instanceof RedirectResponse && str_contains((string) $response->getTargetUrl(), '/auth/login');
                if (! $toLogin) {
                    $back = new RedirectResponse('/my-servers'.($path === 'account' ? '?linked=1' : ''));
                    foreach ($response->headers->getCookies() as $cookie) {
                        $back->headers->setCookie($cookie);
                    }
                    $back->headers->setCookie(\Symfony\Component\HttpFoundation\Cookie::create('orion_site', '', 1, '/', null, null, false, false, 'lax'));

                    return $back;
                }
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: could not send someone back to the website: '.$e->getMessage());
            }
            if ($path !== '') {
                return $response;
            }
            try {
                if ($response instanceof RedirectResponse
                    && str_contains((string) $response->getTargetUrl(), '/auth/login')
                    && OrionHosting::on('home_on_root')) {
                    return OrionHostingPages::home($request);
                }
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: home page at / failed: '.$e->getMessage());
            }

            return $response;
        }

        if ($path === '') {
            $response = $next($request);
            try {
                if ($response instanceof RedirectResponse
                    && str_contains((string) $response->getTargetUrl(), '/auth/login')
                    && OrionHosting::on('home_on_root')) {
                    $home = OrionHostingPages::home($request);
                    foreach ($response->headers->getCookies() as $cookie) {
                        $home->headers->setCookie($cookie);
                    }

                    return $home;
                }
            } catch (\Throwable $e) {
                Log::warning('orion-hosting: home page at / failed: '.$e->getMessage());
            }

            return $response;
        }

        return $next($request);
    }
}
