<?php

// Orion Failure Mail. On the Account page every member has a list of notices with two switches
// each: "Panel" and "Email". For two of them the panel had no email at all, so that switch
// could not be turned on:
//   - Server failures   (an install or a reinstall that failed)
//   - Extension alerts  (an add-on threw an error; only admins get this one)
// This add-on gives both a working Email switch. It stays OFF until a member turns it on.
//
// How, without changing any file of the panel itself:
//   1. the panel's list of notice settings is swapped for a copy that marks the two as
//      "email possible" and saves the member's choice;
//   2. the "server installed" notice is swapped for a copy that also knows how to write the
//      failure email (the panel's own switch "send install emails" still has the last word);
//   3. after an add-on error notice is stored for an admin, an email goes out too if that
//      admin switched it on (at most one per add-on every 6 hours).
//
// To take it out again:  sudo docker compose exec panel php artisan extensions:remove orion-failure-mail
// This file runs in web requests AND in the background worker, on purpose: the worker is the
// one that sends these notices.

require_once __DIR__.'/../OrionFailureMail.php';

try {
    app()->bind(\App\Services\Notifications\NotificationPreferenceService::class, OrionNotificationPreferences::class);
    app()->bind(\App\Notifications\ServerInstalled::class, OrionServerInstalled::class);

    \Illuminate\Support\Facades\Event::listen(
        \Illuminate\Notifications\Events\NotificationSent::class,
        function ($event): void {
            try {
                if ($event->channel !== 'database' || ! $event->notification instanceof \App\Notifications\ExtensionFailed) {
                    return;
                }
                $user = $event->notifiable;
                if (! $user instanceof \App\Models\User) {
                    return;
                }
                if (! app(\App\Services\Notifications\NotificationPreferenceService::class)->isEnabled($user, 'extension-failed', 'email')) {
                    return;
                }
                $name = (string) $event->notification->name;
                // An add-on that keeps failing would otherwise send a mail a minute.
                if (! \Illuminate\Support\Facades\Cache::add('orion-failure-mail:ext:'.$user->id.':'.sha1($name), true, 6 * 3600)) {
                    return;
                }
                $user->notify(new OrionExtensionFailedMail($name));
            } catch (\Throwable $e) {
                // An extra email must never get in the way of the notice itself.
            }
        }
    );
} catch (\Throwable $e) {
    // If the panel changes underneath this add-on, the panel keeps working as it did before it.
}
