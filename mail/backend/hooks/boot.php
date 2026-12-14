<?php

/*
 * Annie Mail: runs once every time the panel starts (web pages and the background worker that
 * sends the mails). It tells the panel to send mail through AnnieMailTransport (see ../AnnieMail.php).
 *
 * The mail logins are NOT in this add-on. They are in /app/var/annie-mail.json inside the panel
 * container, which is /srv/pterodactyl/var/annie-mail.json on orion. If that file is missing or
 * broken, this add-on does nothing and the panel keeps its normal mail setting (writing mails to
 * the log instead of sending them).
 */

require_once __DIR__.'/../AnnieMail.php';

$settings = AnnieMailTransport::readSettings('/app/var/annie-mail.json');
if ($settings === null) {
    return;
}

\Illuminate\Support\Facades\Mail::extend('annie', fn () => new AnnieMailTransport($settings));

config([
    'mail.mailers.annie' => ['transport' => 'annie'],
    'mail.default' => 'annie',
    // The transport sets the real sender for each route; this is only what the panel starts from.
    'mail.from.address' => $settings['main']['from_address'],
    'mail.from.name' => $settings['main']['from_name'],
]);
