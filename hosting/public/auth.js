// Orion Hosting: the website's own log in page (/login) and sign-up page (/register).
// Plain JavaScript, no build step.
//
// The forms talk to the panel's own login and sign-up (same accounts, same robot check, same
// limits). After logging in you land on /my-servers, or on the page named in ?next=.
// Login with Discord or a passkey, and "forgot password", are done on the panel's pages; a
// short-lived mark (cookie orion_site) brings you back to the site afterwards.

(function () {
    'use strict';

    var form = document.getElementById('auth');
    if (!form) return;
    var mode = form.getAttribute('data-mode');
    var sitekey = form.getAttribute('data-sitekey') || '';
    var box = document.getElementById('auth-msg');
    var submit = form.querySelector('button[type=submit]');
    var step1 = form.querySelector('[data-step="1"]');
    var step2 = form.querySelector('[data-step="2"]');
    var widget = null, robot = '', confirmation = '', busy = false;

    // where to go after logging in: only a path on this site
    function next() {
        var wanted = new URLSearchParams(window.location.search).get('next') || '';
        return /^\/(?!\/)[\w\-./?=&%]*$/.test(wanted) && !/^\/auth(\/|$)/.test(wanted) ? wanted : '/my-servers';
    }
    function say(text, good) {
        box.textContent = text;
        box.className = 'msg ' + (good ? 'good' : 'bad');
        box.hidden = !text;
    }
    function working(on) {
        busy = on;
        submit.disabled = on;
        submit.textContent = on ? 'One moment...' : (mode === 'register' ? 'Create account' : 'Log in');
    }
    function value(name) {
        var input = form.elements[name];
        return input ? String(input.value) : '';
    }
    function xsrf() {
        var m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
        return m ? decodeURIComponent(m[1]) : '';
    }
    function post(path, body) {
        // a fresh page has no session yet: ask for one first, then send the form
        return fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' }).then(function () {
            return fetch(path, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf() },
                body: JSON.stringify(body),
            });
        }).then(function (response) {
            return response.json().catch(function () { return null; }).then(function (data) {
                if (response.ok) return (data && data.data) || {};
                var lines = [];
                ((data && data.errors) || []).forEach(function (e) { if (e && e.detail && lines.indexOf(e.detail) < 0) lines.push(e.detail); });
                if (!lines.length && data && data.message) lines.push(data.message);
                if (!lines.length) lines.push(response.status === 429 ? 'Too many tries. Wait a minute and try again.' : 'That did not work (' + response.status + '). Try again in a moment.');
                throw new Error(lines.join('\n'));
            });
        });
    }

    // ---- the robot check (only when the panel has it switched on)
    function showRobot() {
        if (!sitekey) return;
        if (!window.turnstile) { setTimeout(showRobot, 150); return; }
        if (widget !== null) return;
        widget = window.turnstile.render('#captcha', {
            sitekey: sitekey,
            theme: 'light',
            callback: function (token) { robot = token; },
            'expired-callback': function () { robot = ''; },
            'error-callback': function () { robot = ''; },
        });
    }
    function freshRobot() {
        robot = '';
        if (widget !== null && window.turnstile) window.turnstile.reset(widget);
    }

    // ---- messages that come with the address (after pressing the link in the sign-up mail)
    var NOTES = {
        confirmed: ['Your email is confirmed and your account is ready. Log in with your username and password.', true],
        old: ['This link no longer works: it is too old. Please sign up again.', false],
        taken: ['That username or email was taken in the meantime. Please sign up again.', false],
        closed: ['Sign-up is closed at the moment.', false],
        failed: ['Something went wrong while creating the account. Please sign up again.', false],
        out: ['You are logged out.', true],
        // back from "Log in / Create account with Discord or Google" (the discord-join add-on sends these)
        'social-none-discord': ['No Orion account is connected to that Discord account yet. Press "Create account with Discord" below. Already have an account? Log in with your password, then connect Discord on My servers.', false],
        'social-none-google': ['No Orion account is connected to that Google account yet. Press "Create account with Google" below. Already have an account? Log in with your password, then connect Google on My servers.', false],
        'social-unconfirmed-discord': ['Your Discord account has no confirmed email address. Confirm it in Discord (User Settings, My Account) and try again, or sign up with your email below.', false],
        'social-unconfirmed-google': ['Google did not give us a confirmed email address for that account. Sign up with your email below.', false],
        'social-mailbox': ['Please use an account with your normal email address. Throwaway mailboxes are not accepted.', false],
        'social-email-discord': ['You already have an Orion account with the email of that Discord account. Log in with your password here, then connect Discord on My servers.', false],
        'social-email-google': ['You already have an Orion account with that Google address. Log in with your password here, then connect Google on My servers.', false],
        'social-busy': ['Too many sign-ups from your connection. Please try again in an hour.', false],
        'social-failed': ['That login did not go through. Please try again.', false],
    };
    var note = NOTES[new URLSearchParams(window.location.search).get('msg') || ''];
    if (note) say(note[0], note[1]);

    // Already logged in? Then there is nothing to do here.
    fetch('/api/client/account', { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(function (r) {
        if (r.ok) window.location.replace(next());
    }).catch(function () {});

    // Links that finish on the panel's own pages: come back to the site afterwards.
    Array.prototype.forEach.call(form.querySelectorAll('[data-via-panel]'), function (a) {
        a.addEventListener('click', function () { document.cookie = 'orion_site=1; path=/; max-age=1200; samesite=lax'; });
    });

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        if (busy) return;
        say('', false);

        if (mode === 'login' && confirmation) {                       // second step: the code
            var code = value('code').trim();
            if (!code) { say('Type the code from your authenticator app.', false); return; }
            working(true);
            post('/auth/login/checkpoint', /^\d{6}$/.test(code)
                ? { confirmation_token: confirmation, authentication_code: code }
                : { confirmation_token: confirmation, recovery_token: code })
                .then(function () { window.location.href = next(); })
                .catch(function (e) { say(e.message, false); working(false); });
            return;
        }

        if (sitekey && !robot) { say('Tick the "I am human" box first. If it is still loading, wait a second.', false); return; }

        if (mode === 'login') {
            if (!value('user').trim() || !value('password')) { say('Type your username or email and your password.', false); return; }
            working(true);
            post('/auth/login', { user: value('user').trim(), password: value('password'), 'cf-turnstile-response': robot })
                .then(function (data) {
                    if (data.complete) { window.location.href = next(); return; }
                    confirmation = data.confirmation_token || '';
                    if (!confirmation) throw new Error('That did not work. Try again in a moment.');
                    step1.hidden = true;
                    step2.hidden = false;
                    working(false);
                    submit.textContent = 'Check the code';
                    form.elements.code.focus();
                })
                .catch(function (e) { say(e.message, false); freshRobot(); working(false); });
            return;
        }

        // sign-up
        var missing = ['first_name', 'last_name', 'username', 'email', 'password'].filter(function (n) { return !value(n).trim(); });
        if (missing.length) { say('Fill in every field.', false); return; }
        if (value('password').length < 8) { say('The password needs 8 letters or more.', false); return; }
        if (value('password') !== value('password_confirmation')) { say('The two passwords are not the same.', false); return; }
        working(true);
        post('/auth/register', {
            first_name: value('first_name').trim(), last_name: value('last_name').trim(), username: value('username').trim(), email: value('email').trim(),
            password: value('password'), password_confirmation: value('password_confirmation'), 'cf-turnstile-response': robot,
        }).then(function (data) {
            if (data.user) { window.location.href = next(); return; }   // a panel that logs in straight away
            step1.hidden = true;
            submit.hidden = true;
            say('Almost done. We sent a mail to ' + value('email').trim() + ' with a link. Press it to finish creating your account. No mail after a few minutes? Look in the spam folder.', true);
        }).catch(function (e) { say(e.message, false); freshRobot(); working(false); });
    });

    showRobot();
})();
