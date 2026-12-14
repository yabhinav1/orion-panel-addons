<?php

// Orion Sign-up. The panel's own "Create account" makes the account at once, with nothing
// that proves the email address is real. This add-on swaps in its own handling:
//
//   1. The person fills in the normal sign-up page. Nothing is created yet: the details are
//      kept for an hour and a mail with a link goes to the address they gave.
//   2. Pressing that link creates the account. No press, no account.
//
// Sign-up is closed in /srv/pterodactyl/docker-compose.yml (PANEL_REGISTRATION_ENABLED false)
// and stays that way: it is this add-on that opens it, on every page request. If the add-on
// is ever missing or switched off, sign-up is simply closed again, never open without the
// email check.

require_once __DIR__.'/../OrionSignup.php';

$orionSignup = require __DIR__.'/../settings.php';

app()->instance('orion-signup.settings', $orionSignup);
app()->bind(\App\Http\Controllers\Auth\RegisterController::class, OrionSignupController::class);
// Login page: a clear hint for people who have not pressed the link in the mail yet.
app()->bind(\App\Http\Controllers\Auth\LoginController::class, OrionSignupLoginController::class);

// After everything else has started (so the panel's own settings are loaded first).
app()->booted(function () use ($orionSignup): void {
    $open = (bool) ($orionSignup['enabled'] ?? false);
    if ($open) {
        // Admin -> Settings has its own sign-up switch. Switched off there = closed.
        try {
            $row = \Illuminate\Support\Facades\DB::table('settings')
                ->where('key', 'settings::panel:auth:registration_enabled')->value('value');
            if ($row !== null && in_array(strtolower((string) $row), ['false', '0', ''], true)) {
                $open = false;
            }
        } catch (\Throwable $e) {
            $open = false;
        }
    }
    config(['panel.auth.registration_enabled' => $open]);
});
