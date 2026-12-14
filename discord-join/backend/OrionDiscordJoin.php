<?php

use App\Events\Auth\DirectLogin;
use App\Http\Controllers\Auth\SocialLoginController;
use App\Models\SocialLogin;
use App\Models\User;
use App\Rules\Username;
use App\Services\Users\UserCreationService;
use App\Support\LoginDestination;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

/**
 * Takes the place of the panel's SocialLoginController (see hooks/boot.php). Two jobs:
 *
 * 1. Since 1.0: a member who links Discord on their Account page is added to the support server.
 * 2. Since 1.1: "Create account with Discord / Google". The panel itself only logs in accounts that
 *    were connected before; anyone else is told "not linked". Now a person who pressed one of the
 *    "Create account with ..." buttons on the website's sign-up page gets an account made from what
 *    Discord or Google says about them (their confirmed email, their name), already connected, and is
 *    logged in. No password and no confirmation mail: Discord or Google has confirmed the address.
 *
 * Everything the panel did before still runs first, unchanged (parent::callback). The new part only
 * steps in after the panel has answered "not linked".
 */
final class OrionDiscordJoinController extends SocialLoginController
{
    public const SETTINGS_FILE = '/app/var/orion-discord.json';

    /** Providers a new account may be made with. */
    private const SIGNUP_WITH = ['discord' => 'Discord', 'google' => 'Google'];

    /** Session note: "this person pressed Create account with <provider>". */
    private const INTENT = 'orion_social_signup';

    /** @return array{bot_token: string, guild_id: string}|null */
    public static function settings(): ?array
    {
        static $cached = false;
        if ($cached !== false) {
            return $cached;
        }
        $cached = null;
        if (is_readable(self::SETTINGS_FILE)) {
            $data = json_decode((string) file_get_contents(self::SETTINGS_FILE), true);
            if (is_array($data) && ! empty($data['bot_token']) && ! empty($data['guild_id'])
                && preg_match('/^\d{17,20}$/', (string) $data['guild_id'])) {
                $cached = ['bot_token' => (string) $data['bot_token'], 'guild_id' => (string) $data['guild_id']];
            }
        }

        return $cached;
    }

    /**
     * Sending the person to Discord or Google. While linking (logged in) and while creating an
     * account, Discord is also asked for "join servers".
     */
    public function redirect(string $provider)
    {
        $guest = ! Auth::check();
        // /auth/login/discord?signup=1 is the "Create account with Discord" button.
        $signup = $guest && isset(self::SIGNUP_WITH[$provider]) && request()->query('signup') === '1';
        try {
            if ($guest) {
                $signup ? request()->session()->put(self::INTENT, $provider) : request()->session()->forget(self::INTENT);
            }
        } catch (\Throwable $e) {
            // No session: the person is simply told to use the sign-up button again.
        }

        if ($provider === 'discord' && (! $guest || $signup) && self::settings() !== null) {
            try {
                if ($this->configureDriver('discord')) {
                    // The panel reuses this same driver in parent::redirect(), so the extra
                    // permission set here is part of the address it builds.
                    Socialite::driver('discord')->scopes(['guilds.join']);
                }
            } catch (\Throwable $e) {
                // Fall through: linking still works, only without the join.
            }
        }

        return parent::redirect($provider);
    }

    /** Coming back from Discord or Google. */
    public function callback(Request $request, string $provider)
    {
        $settings = self::settings();
        $wasGuest = ! Auth::check();
        $linking = $provider === 'discord' && ! $wasGuest && $settings !== null;
        $hadLink = $linking && SocialLogin::query()
            ->where('user_id', Auth::id())->where('provider', 'discord')->exists();
        $intent = false;
        try {
            $intent = $wasGuest && $request->session()->pull(self::INTENT) === $provider;
        } catch (\Throwable $e) {
            $intent = false;
        }

        $response = parent::callback($request, $provider);

        if ($linking && ! $hadLink) {
            try {
                $link = SocialLogin::query()
                    ->where('user_id', Auth::id())->where('provider', 'discord')->first();
                if ($link && ! empty($link->provider_token)) {
                    $status = self::join($settings, (string) $link->provider_user_id, (string) $link->provider_token);
                    // 201 = added now, 204 = was a member already.
                    if ($status === 201 && $response instanceof RedirectResponse) {
                        $response->with('success', 'Account linked successfully. You were also added to the Annie support server on Discord.');
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('orion-discord-join: could not add a member to the support server: '.$e->getMessage());
            }
        }

        // ---- since 1.1: nobody is logged in after the panel's own handling
        if (! $wasGuest || Auth::check() || ! isset(self::SIGNUP_WITH[$provider]) || ! $response instanceof RedirectResponse) {
            return $response;
        }
        try {
            $notLinked = $request->session()->get('error') === trans('auth.social.not_linked', ['provider' => ucfirst($provider)]);
            if (! $notLinked) {
                // Something else went wrong (cancelled at Discord, an old link, ...): the panel's
                // message, shown on the website's own log in page when the person came from there.
                return self::fromSite($request) ? self::back($request, 'login', 'social-failed') : $response;
            }

            return $this->signUp($request, $provider, $intent) ?? $response;
        } catch (\Throwable $e) {
            Log::warning('orion-discord-join: sign-up with '.$provider.' failed: '.$e->getMessage());

            return $response;
        }
    }

    /**
     * The panel said "this Discord / Google account is not connected to any account here".
     * Returns where to send the person, or null to keep the panel's own answer.
     */
    private function signUp(Request $request, string $provider, bool $intent): ?RedirectResponse
    {
        try {
            // The same driver the panel just used: it still holds what Discord / Google answered,
            // so nothing is asked a second time. If it does not, this throws and nothing changes.
            $social = Socialite::driver($provider)->user();
        } catch (\Throwable $e) {
            return null;
        }
        $id = (string) $social->getId();
        if ($id === '') {
            return null;
        }
        if (SocialLogin::query()->where('provider', $provider)->where('provider_user_id', $id)->exists()) {
            return null;     // connected after all (a link whose account is gone): leave it to the panel
        }

        // Pressed "Log in with ...", not "Create account with ...": never make an account by surprise.
        // (Someone with an account and another Discord email would get a second, empty one.)
        if (! $intent) {
            return self::back($request, 'register', 'social-none-'.$provider);
        }
        if (! config('panel.auth.registration_enabled', false)) {
            return self::back($request, 'login', 'closed');
        }

        $raw = is_array($social->user ?? null) ? $social->user : [];
        $email = strtolower(trim((string) $social->getEmail()));
        $confirmed = $provider === 'discord'
            ? ($raw['verified'] ?? false) === true
            : filter_var($raw['email_verified'] ?? ($raw['verified_email'] ?? false), FILTER_VALIDATE_BOOLEAN);
        if ($email === '' || ! $confirmed || filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 191) {
            return self::back($request, 'register', 'social-unconfirmed-'.$provider);
        }

        $rules = app()->bound('orion-signup.settings') ? (array) app('orion-signup.settings') : [];
        $domain = (string) substr(strrchr($email, '@') ?: '', 1);
        if (in_array($domain, $rules['blocked_email_domains'] ?? [], true)) {
            return self::back($request, 'register', 'social-mailbox');
        }
        if (User::query()->where('email', $email)->exists()) {
            // Not connected by itself: the person proves the account is theirs with its password first.
            return self::back($request, 'login', 'social-email-'.$provider);
        }

        // The same per-connection limit as the sign-up form (and counted together with it).
        $ipKey = 'orion-signup:ip:'.sha1((string) $request->ip());
        if (RateLimiter::tooManyAttempts($ipKey, (int) ($rules['per_address_per_hour'] ?? 3))) {
            return self::back($request, 'register', 'social-busy');
        }

        [$first, $last] = self::names($provider, $social, $raw);
        try {
            $user = app(UserCreationService::class)->handle([
                'email' => $email,
                'username' => self::username($provider, $social, $email),
                'name_first' => $first,
                'name_last' => $last,
                // Nobody knows this password. "Forgot your password?" sets a real one whenever wanted.
                'password' => Str::random(40),
                'root_admin' => false,
            ]);
            $user->socialLogins()->create([
                'provider' => $provider,
                'provider_user_id' => $id,
                'provider_token' => $social instanceof SocialiteUser ? $social->token : null,
                'provider_refresh_token' => $social instanceof SocialiteUser ? $social->refreshToken : null,
            ]);
        } catch (\Throwable $e) {
            Log::error('orion-discord-join: could not create an account with '.$provider.': '.$e->getMessage());

            return self::back($request, 'register', 'failed');
        }
        RateLimiter::hit($ipKey, 3600);

        if ($provider === 'discord' && ($settings = self::settings()) !== null && $social instanceof SocialiteUser && ! empty($social->token)) {
            try {
                self::join($settings, $id, (string) $social->token);
            } catch (\Throwable $e) {
                Log::warning('orion-discord-join: could not add a new member to the support server: '.$e->getMessage());
            }
        }
        try {
            if (class_exists('OrionSignupController', false) && method_exists('OrionSignupController', 'tellOwner')) {
                OrionSignupController::tellOwner($user, 'made with '.self::SIGNUP_WITH[$provider]);
            }
        } catch (\Throwable $e) {
            // only the owner's notice
        }

        $request->session()->forget('error');
        Auth::login($user);
        $request->session()->regenerate();
        Event::dispatch(new DirectLogin($user, false));

        $to = class_exists('OrionHostingGate', false) ? '/my-servers?welcome='.$provider : LoginDestination::pull($request);

        return self::leaveSite(redirect($to));
    }

    /** Adds a Discord account to the support server. Returns Discord's answer (201 added, 204 was there). */
    private static function join(array $settings, string $discordId, string $token): int
    {
        $status = Http::withHeaders(['Authorization' => 'Bot '.$settings['bot_token']])
            ->timeout(8)
            ->put('https://discord.com/api/v10/guilds/'.$settings['guild_id'].'/members/'.$discordId, [
                'access_token' => $token,
            ])->status();
        if ($status !== 201 && $status !== 204) {
            Log::warning('orion-discord-join: Discord answered '.$status.' when adding a member to the support server.');
        }

        return $status;
    }

    /** A free username the panel accepts (a-z 0-9 . _ -, starts and ends with a letter or digit), from the person's name. */
    public static function username(string $provider, $social, string $email): string
    {
        $wanted = $provider === 'discord' ? (string) $social->getName() : (string) strstr($email, '@', true);
        $base = strtolower((string) preg_replace('/[^A-Za-z0-9._-]+/', '', Str::ascii($wanted)));
        $base = trim($base, '._-');
        if (strlen($base) < 3) {
            $base = 'member'.$base;
        }
        $base = rtrim(substr($base, 0, 40), '._-');
        $name = $base;
        for ($i = 0; $i < 50; $i++) {
            if (preg_match(Username::VALIDATION_REGEX, $name) && ! User::query()->where('username', $name)->exists()) {
                return $name;
            }
            $name = $base.random_int(10, 9999);
        }

        return 'member'.strtolower(Str::random(10));
    }

    /** @return array{0: string, 1: string} first and last name; the panel wants both filled in */
    public static function names(string $provider, $social, array $raw): array
    {
        $clean = fn ($v) => trim(mb_substr((string) preg_replace('/[\x00-\x1f<>]+/u', '', (string) $v), 0, 191));
        if ($provider === 'google') {
            $first = $clean($raw['given_name'] ?? '');
            $last = $clean($raw['family_name'] ?? '');
            if ($first !== '' && $last !== '') {
                return [$first, $last];
            }
        }
        $full = $clean($provider === 'discord' ? ($raw['global_name'] ?? '') : $social->getName());
        if ($full === '') {
            $full = $clean($social->getName()) ?: 'Member';
        }
        $parts = preg_split('/\s+/u', $full, 2) ?: [$full];

        return [$parts[0], isset($parts[1]) && $parts[1] !== '' ? $parts[1] : '-'];
    }

    /** Did this person start on the website's own log in or sign-up page? (Those set this cookie on the button.) */
    private static function fromSite(Request $request): bool
    {
        // Read from the raw header: the website's script sets this cookie itself, and the panel
        // throws away every cookie it did not write before a controller gets to see it.
        return class_exists('OrionHostingGate', false)
            && preg_match('/(?:^|;\s*)orion_site=[^;]/', (string) $request->headers->get('cookie', '')) === 1;
    }

    /** Takes the "came from the website" cookie away again: it has done its job. */
    private static function leaveSite(RedirectResponse $to): RedirectResponse
    {
        $to->headers->setCookie(\Symfony\Component\HttpFoundation\Cookie::create('orion_site', '', 1, '/', null, null, false, false, 'lax'));

        return $to;
    }

    /**
     * Back to the website's own page with a short code for the message (public/auth.js of the
     * hosting add-on knows the texts), or, without that add-on, to the panel's login page.
     * Texts here must not contain quote marks or < > &: the panel prints them into its page as codes.
     */
    private static function back(Request $request, string $page, string $code): RedirectResponse
    {
        $request->session()->forget('error');
        if (class_exists('OrionHostingGate', false)) {
            return self::leaveSite(redirect('/'.$page.'?msg='.$code));
        }
        $texts = [
            'social-none' => 'No account is connected to that login yet. Create an account first, or log in with your password and connect it on your Account page.',
            'social-unconfirmed' => 'That account has no confirmed email address. Confirm it there first, or sign up with your email.',
            'social-mailbox' => 'Please use an account with your normal email address. Throwaway mailboxes are not accepted.',
            'social-email' => 'You already have an account with that email address. Log in with your password, then connect it on your Account page.',
            'social-busy' => 'Too many sign-ups from your connection. Please try again in an hour.',
            'social-failed' => 'That login did not work. Please try again.',
            'closed' => 'Sign-up is closed at the moment.',
            'failed' => 'Something went wrong while creating the account. Please try again.',
        ];
        $key = (string) preg_replace('/-(discord|google)$/', '', $code);

        return redirect()->route('auth.login')->with('error', $texts[$key] ?? $texts['social-failed']);
    }
}
