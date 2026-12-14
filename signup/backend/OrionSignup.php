<?php

use App\Exceptions\DisplayException;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegisterController;
use Illuminate\Contracts\Auth\Authenticatable;
use App\Models\User;
use App\Rules\Username;
use App\Services\Users\UserCreationService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Takes the place of the panel's RegisterController (see hooks/boot.php). The address, the
 * robot check (captcha) and the panel's own request limit in front of it stay as they are.
 *
 * Messages shown on the login page must not contain quote marks or < > &: the panel prints
 * them into the page in a way that would show those as codes.
 */
final class OrionSignupController extends RegisterController
{
    /** The sign-up page. The link in the mail also comes here, with ?confirm=... added. */
    public function index(): View
    {
        $token = request()->query('confirm');
        if (is_string($token) && $token !== '') {
            throw new HttpResponseException($this->confirm($token));
        }

        return parent::index();
    }

    /** Step 1: the filled-in sign-up page. Keeps the details and mails the link. */
    public function register(Request $request): JsonResponse
    {
        abort_unless(config('panel.auth.registration_enabled', false), 404);
        $settings = app('orion-signup.settings');

        $request->validate([
            'email' => 'required|email:strict|max:191|unique:users,email',
            'username' => ['required', 'string', 'min:3', 'max:191', 'unique:users,username', new Username()],
            'first_name' => 'required|string|max:191',
            'last_name' => 'required|string|max:191',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $email = trim((string) $request->input('email'));
        $domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));
        if (in_array($domain, $settings['blocked_email_domains'] ?? [], true)) {
            throw ValidationException::withMessages([
                'email' => 'Please use your normal email address. Throwaway mailboxes are not accepted.',
            ]);
        }

        $ipKey = 'orion-signup:ip:'.sha1((string) $request->ip());
        $mailKey = 'orion-signup:mail:'.sha1(strtolower($email));
        $dayKey = 'orion-signup:day:'.gmdate('Y-m-d');
        if (RateLimiter::tooManyAttempts($mailKey, 1)) {
            throw ValidationException::withMessages([
                'email' => 'We already sent a link to this address a moment ago. Check your inbox and spam folder, or try again in a few minutes.',
            ]);
        }
        if (RateLimiter::tooManyAttempts($ipKey, (int) $settings['per_address_per_hour'])) {
            throw ValidationException::withMessages([
                'email' => 'Too many sign-ups from your connection. Please try again in an hour.',
            ]);
        }
        if (RateLimiter::tooManyAttempts($dayKey, (int) $settings['mails_per_day'])) {
            throw ValidationException::withMessages([
                'email' => 'Sign-up is full for today. Please try again tomorrow.',
            ]);
        }

        $minutes = (int) $settings['link_minutes'];
        $token = Str::random(48);
        $pendingKey = 'orion-signup:pending:'.hash('sha256', $token);
        Cache::put($pendingKey, [
            'email' => $email,
            'username' => (string) $request->input('username'),
            'name_first' => (string) $request->input('first_name'),
            'name_last' => (string) $request->input('last_name'),
            // Only the scrambled form of the password is kept, never the password itself.
            'password_hash' => Hash::make((string) $request->input('password')),
        ], now()->addMinutes($minutes));
        // So the login page can say "confirm your email first" instead of "no such account".
        Cache::put(self::waitingKey($email), true, now()->addMinutes($minutes));
        Cache::put(self::waitingKey((string) $request->input('username')), true, now()->addMinutes($minutes));

        try {
            Notification::route('mail', $email)->notifyNow(new OrionSignupMail(
                (string) $request->input('first_name'),
                url('/auth/register').'?confirm='.$token,
                $minutes,
            ));
        } catch (\Throwable $e) {
            Cache::forget($pendingKey);
            Cache::forget(self::waitingKey($email));
            Cache::forget(self::waitingKey((string) $request->input('username')));
            Log::warning('orion-signup: the confirmation mail could not be sent: '.$e->getMessage());
            throw ValidationException::withMessages([
                'email' => 'We could not send the email right now. Please try again in a few minutes.',
            ]);
        }

        RateLimiter::hit($mailKey, ((int) $settings['minutes_between_same_email']) * 60);
        RateLimiter::hit($ipKey, 3600);
        RateLimiter::hit($dayKey, 86400);

        $request->session()->flash('success', 'Almost done. We sent you an email with a link. Open it to finish creating your account.');

        // The sign-up page goes to "intended" when it gets complete = true.
        return new JsonResponse(['data' => ['complete' => true, 'intended' => '/auth/login']]);
    }

    /** Cache key that marks a username or email as "signed up, link not pressed yet". */
    public static function waitingKey(string $nameOrEmail): string
    {
        return 'orion-signup:waiting:'.sha1(strtolower(trim($nameOrEmail)));
    }

    /**
     * Where the link from the mail ends: on the website's own log in page (/login, from the
     * hosting add-on) with a short code for the message, or, without that add-on, on the
     * panel's login page with the message itself.
     */
    private static function after(string $code, string $kind, string $text): RedirectResponse
    {
        if (class_exists('OrionHostingGate', false)) {
            return redirect('/login?msg='.$code);
        }

        return redirect('/auth/login')->with($kind, $text);
    }

    /** Step 2: the link from the mail. Creates the account and sends the person to the login page. */
    private function confirm(string $token): RedirectResponse
    {
        $hash = hash('sha256', $token);
        $ready = 'Your email is confirmed and your account is ready. Log in with your username and password.';

        if (! config('panel.auth.registration_enabled', false)) {
            return self::after('closed', 'error', 'Sign-up is closed at the moment.');
        }

        $pending = Cache::pull('orion-signup:pending:'.$hash);
        if (! is_array($pending)) {
            // Pressed twice, or a mail program opened the link before the person did.
            if (Cache::has('orion-signup:done:'.$hash)) {
                return self::after('confirmed', 'success', $ready);
            }

            return self::after('old', 'error', 'This link no longer works: it is too old. Please sign up again.');
        }

        Cache::forget(self::waitingKey($pending['email']));
        Cache::forget(self::waitingKey($pending['username']));

        if (User::query()->where('email', $pending['email'])->orWhere('username', $pending['username'])->exists()) {
            return self::after('taken', 'error', 'That username or email was taken in the meantime. Please sign up again.');
        }

        try {
            $user = app(UserCreationService::class)->handle([
                'email' => $pending['email'],
                'username' => $pending['username'],
                'name_first' => $pending['name_first'],
                'name_last' => $pending['name_last'],
                'password' => Str::random(40),
                'root_admin' => false,
            ]);
            // Put the password the person chose (kept only in scrambled form) on the account.
            DB::table('users')->where('id', $user->id)->update(['password' => $pending['password_hash']]);
        } catch (\Throwable $e) {
            Log::error('orion-signup: could not create the account: '.$e->getMessage());

            return self::after('failed', 'error', 'Something went wrong while creating the account. Please sign up again.');
        }

        Cache::put('orion-signup:done:'.$hash, true, now()->addDay());
        self::tellOwner($user);

        return self::after('confirmed', 'success', $ready);
    }

    /**
     * A line in the owner's Discord channel for every new account, because a new account has
     * no server until the owner gives it one. The channel's webhook address is in
     * /srv/pterodactyl/var/orion-notify.json ("discord_webhook"); no file, no message.
     */
    public static function tellOwner(User $user, string $how = ''): void
    {
        try {
            $file = '/app/var/orion-notify.json';
            if (! is_readable($file)) {
                return;
            }
            $settings = json_decode((string) file_get_contents($file), true);
            $url = is_array($settings) ? ($settings['discord_webhook'] ?? '') : '';
            if (! is_string($url) || ! str_starts_with($url, 'https://')) {
                return;
            }
            \Illuminate\Support\Facades\Http::timeout(5)->post($url, [
                'content' => 'New Orion account'.($how !== '' ? ' ('.$how.')' : '').': **'.$user->username.'** ('.$user->email.'). It has no server yet. To give it one: Admin -> Servers -> Create.',
                'allowed_mentions' => ['parse' => []],
            ]);
        } catch (\Throwable $e) {
            Log::warning('orion-signup: could not tell the owner about a new account: '.$e->getMessage());
        }
    }
}

/**
 * Takes the place of the panel's LoginController for one thing only: someone who signed up but
 * has not pressed the link in the mail yet has no account, and the panel would tell them
 * "No account matching those credentials could be found". They get a clear hint instead.
 */
final class OrionSignupLoginController extends LoginController
{
    protected function sendFailedLoginResponse(Request $request, ?Authenticatable $user = null, ?string $message = null)
    {
        $typed = (string) $request->input('user');
        if ($user === null && $typed !== '' && Cache::has(OrionSignupController::waitingKey($typed))) {
            $this->incrementLoginAttempts($request);
            throw new DisplayException('Your account is not ready yet. Open the email we sent you (look in the spam folder too) and press "Create my account". Then log in here.');
        }

        return parent::sendFailedLoginResponse($request, $user, $message);
    }
}

/** The mail with the link. Sent at once (not through the queue), so a failure is seen at sign-up. */
final class OrionSignupMail extends BaseNotification
{
    public function __construct(public string $firstName, public string $url, public int $minutes) {}

    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        $name = config('app.name');

        return (new MailMessage())
            ->subject('Confirm your email for '.$name)
            ->greeting('Hello '.$this->firstName.'!')
            ->line('Someone, hopefully you, asked for an account on '.$name.' with this email address.')
            ->line('Press the button to confirm the address is yours. Your account is created the moment you do.')
            ->action('Create my account', $this->url)
            ->line('The link works for '.$this->minutes.' minutes. If this was not you, just ignore this mail: no account is made.');
    }
}
