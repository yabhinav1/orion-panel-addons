<?php

// Settings of the Orion Sign-up add-on. After changing anything here, run
//   sudo sh /srv/pterodactyl/orion-signup-src/install-on-orion.sh
return [
    // false closes sign-up again (the "Create account" link disappears from the login page).
    // The switch in Admin -> Settings also closes it; both must allow it for sign-up to be open.
    'enabled' => true,

    // How long the link in the mail works.
    'link_minutes' => 60,

    // Limits against junk. A sign-up mail is only sent while all three allow it.
    'per_address_per_hour' => 3,     // sign-ups from one internet address (one person's connection)
    'minutes_between_same_email' => 10, // so nobody can flood one mailbox with our mails
    'mails_per_day' => 50,           // all sign-up mails together; the mail service gives 300 a day
                                     // and the website uses the same one

    // Throwaway mailbox services. Sign-ups with these are refused.
    'blocked_email_domains' => [
        'mailinator.com', 'guerrillamail.com', 'guerrillamail.net', 'sharklasers.com', 'grr.la',
        '10minutemail.com', '10minutemail.net', 'tempmail.com', 'temp-mail.org', 'tempmail.net',
        'yopmail.com', 'yopmail.net', 'throwawaymail.com', 'trashmail.com', 'getnada.com',
        'dispostable.com', 'maildrop.cc', 'mailnesia.com', 'fakeinbox.com', 'tempr.email',
        'discard.email', 'mohmal.com', 'emailondeck.com', 'moakt.com', 'tmpmail.org',
        'tmpmail.net', 'mail.tm', 'tempmailo.com', 'minuteinbox.com', 'spamgourmet.com',
        'mailcatch.com', 'inboxkitten.com', 'burnermail.io', 'tempinbox.com', 'mytemp.email',
        'tmail.ws', 'dropmail.me', '1secmail.com', '1secmail.net', '1secmail.org',
    ],
];
