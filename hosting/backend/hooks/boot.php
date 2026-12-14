<?php

// Orion Hosting: runs once every time the panel starts handling something.
//
//   1. puts the door for /home, /status and /rules in front of normal page requests
//   2. adds "Hosting" to the admin area's side menu (it opens the owner's page)
//   3. has the panel's own clock run two small jobs: every five minutes note whether each
//      machine answers (for the status page), and every fifteen minutes the renew check
//      (reminder mail, suspend what was not renewed, delete what stayed suspended), and every two
//      minutes the server watch (crashes, daily backups, usage graphs; OrionHostingCare.php), and every
//      three minutes a look for online payments that were not reported back (OrionHostingPay.php)
//   4. when a server is deleted, it is no longer counted on a plan

require_once __DIR__.'/../OrionHosting.php';
require_once __DIR__.'/../OrionHostingVps.php';
require_once __DIR__.'/../OrionHostingCloud.php';
require_once __DIR__.'/../OrionHostingPages.php';
require_once __DIR__.'/../OrionHostingAdmin.php';
require_once __DIR__.'/../OrionHostingGate.php';
require_once __DIR__.'/../OrionHostingDeals.php';
require_once __DIR__.'/../OrionHostingSleep.php';
require_once __DIR__.'/../OrionHostingShare.php';
require_once __DIR__.'/../OrionHostingAdminMore.php';
require_once __DIR__.'/../OrionHostingCare.php';
require_once __DIR__.'/../OrionHostingTickets.php';
require_once __DIR__.'/../OrionHostingPay.php';
require_once __DIR__.'/../OrionHostingStore.php';
require_once __DIR__.'/../OrionHostingWatch.php';
require_once __DIR__.'/../OrionHostingProxy.php';
require_once __DIR__.'/../OrionHostingPull.php';
require_once __DIR__.'/../OrionHostingLogs.php';

try {
    app('router')->prependMiddlewareToGroup('web', OrionHostingGate::class);
} catch (\Throwable $e) {
    \Illuminate\Support\Facades\Log::warning('orion-hosting: the public pages could not be switched on: '.$e->getMessage());
}

// version 2.12: share links (Google Drive, Dropbox, a GitHub file page) in "URL Download" on a server's
// Files page. Added at the END of the group, so the panel has already checked who is asking.
try {
    app('router')->pushMiddlewareToGroup('client-api', OrionHostingPull::class);
} catch (\Throwable $e) {
    \Illuminate\Support\Facades\Log::warning('orion-hosting: share links in URL Download could not be switched on: '.$e->getMessage());
}

// version 2.12.1: the panel lets a server start only 5 link downloads in 10 minutes, which a member
// installing plugins by link runs out of almost at once ("Too Many Attempts"). Raised to 20. The panel
// sets its own number after add-ons load, so ours is put in place once everything has started.
try {
    app()->booted(function (): void {
        \Illuminate\Support\Facades\RateLimiter::for('api.client:server-resource:filepull', function (\Illuminate\Http\Request $request) {
            $server = $request->route()?->parameter('server');

            return \Illuminate\Cache\RateLimiting\Limit::perMinutes(10, 20)
                ->by($server instanceof \App\Models\Server ? $server->uuid : (string) $request->ip());
        });
    });
} catch (\Throwable $e) {
    \Illuminate\Support\Facades\Log::warning('orion-hosting: the link download limit could not be raised: '.$e->getMessage());
}

// version 2.6: while annie.monster is lost, every link and mail the panel makes uses its own address
// (APP_URL, panel.annie.dpdns.org), also for visitors who still came in through panel.annie.monster.
try {
    if (\Illuminate\Support\Facades\Cache::get('orion-hosting:site-fallback') === 1) {      // kept in step by OrionHostingWatch::syncFallback()
        \Illuminate\Support\Facades\URL::forceRootUrl((string) config('app.url'));
    }
} catch (\Throwable) {
    // no database yet (first install): nothing to switch
}

// version 2.7: what an admin does on a member's server (open files, edit, start, stop) is left out of
// that server's Activity log. The panel's own option (APP_ACTIVITY_HIDE_ADMIN), switched on here so the
// panel needs no restart. Switch: Admin -> Hosting -> Settings -> Alerts and safety (on unless set off).
try {
    if (\Illuminate\Support\Facades\Cache::get('orion-hosting:hide-admin') !== 0) {      // kept in step by OrionHosting::saveSettings()
        config(['activity.hide_admin_activity' => true]);
    }
} catch (\Throwable) {
    // no cache yet: the panel's default stays
}

// version 2.9: the SFTP address on a server's Settings page. The panel shows the machine's own name,
// but a machine's name may go through a web proxy such as Cloudflare, which does not carry SFTP. For a
// machine listed in the setting sftp_hosts the page shows that name instead (OrionHostingProxy::sftpHost).
// The machine's own name stays as it is: the panel uses it to talk to the engine.
if (class_exists(\App\Transformers\Api\Client\ServerTransformer::class) && ! class_exists('OrionHostingSftpTransformer', false)) {
    final class OrionHostingSftpTransformer extends \App\Transformers\Api\Client\ServerTransformer
    {
        public function transform(\App\Models\Server $server): array
        {
            $out = parent::transform($server);
            try {
                $host = OrionHostingProxy::sftpHost((int) $server->node_id);
                if ($host !== '' && isset($out['sftp_details']) && is_array($out['sftp_details'])) {
                    $out['sftp_details']['ip'] = $host;
                }
            } catch (\Throwable) {
                // keep what the panel said
            }

            return $out;
        }
    }
}
if (class_exists('OrionHostingSftpTransformer', false)) {
    app()->bind(\App\Transformers\Api\Client\ServerTransformer::class, OrionHostingSftpTransformer::class);
}

// version 2.9: a note under the "Launch SFTP" button on a server's Settings page. The button only asks
// the computer to open an SFTP app; without one nothing happens, which looks broken. The panel has no
// extension slot there, so a few lines of script put the note under the button's row whenever the page
// shows it. The 'below-container' part of the page is free (another add-on may use 'assets').
if (! app()->runningInConsole()) {
    \Illuminate\Support\Facades\View::composer('templates.wrapper', function ($view): void {
        $js = <<<'JS'
<script>
(function () {
  var TEXT = 'This opens the SFTP app on your computer (like WinSCP or FileZilla), which asks for your panel password. Nothing happens? Install WinSCP (free) or FileZilla, or open the app yourself and type in the address and username above.';
  function add() {
    var links = document.querySelectorAll('a[href^="sftp://"]');
    for (var i = 0; i < links.length; i++) {
      var row = links[i].parentElement && links[i].parentElement.parentElement;
      if (!row || (row.nextElementSibling && row.nextElementSibling.getAttribute('data-orion-sftp-note'))) continue;
      var p = document.createElement('p');
      p.setAttribute('data-orion-sftp-note', '1');
      p.textContent = TEXT;
      p.style.cssText = 'margin-top:12px;font-size:12px;line-height:1.5;opacity:.75';
      row.insertAdjacentElement('afterend', p);
    }
  }
  var waiting = false;
  new MutationObserver(function () {
    if (waiting) return;
    waiting = true;
    requestAnimationFrame(function () { waiting = false; add(); });
  }).observe(document.documentElement, { childList: true, subtree: true });
  add();
})();
</script>
JS;
        // 2026-12-09: a file bigger than the machine's web upload limit (1 GB on a machine reached directly,
        // 100 MB behind Cloudflare) fails with an unclear error. When one is picked or dropped
        // on a Files page, a message says how big the limit is and to use SFTP or Pull instead.
        try {
            $limits = \App\Models\Node::query()->pluck('upload_size', 'name')->map(fn ($v) => (int) $v)->all();
        } catch (\Throwable) {
            $limits = [];
        }
        $js .= '<script>window.ORION_UPLOAD_MB='.json_encode((object) $limits, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT).';</script>'.<<<'JS'
<script>
(function () {
  var nodeOf = {};
  function server() { var m = location.pathname.match(/^\/server\/([0-9a-f]{8})\/files/); return m ? m[1] : null; }
  function limitFor(id) {
    if (nodeOf[id] === undefined) {
      nodeOf[id] = fetch('/api/client/servers/' + id, { credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
        .then(function (r) { return r.json(); })
        .then(function (d) { return (window.ORION_UPLOAD_MB || {})[d && d.attributes && d.attributes.node] || 0; })
        .catch(function () { return 0; });
    }
    return nodeOf[id];
  }
  function say(name, mb) {
    var old = document.getElementById('orion-upload-note');
    if (old) old.remove();
    var box = document.createElement('div');
    box.id = 'orion-upload-note';
    box.setAttribute('role', 'alert');
    box.style.cssText = 'position:fixed;left:50%;bottom:24px;transform:translateX(-50%);z-index:99999;max-width:560px;width:calc(100% - 32px);background:#111827;color:#f3f4f6;border:1px solid #f59e0b;border-radius:10px;padding:14px 40px 14px 16px;font-size:14px;line-height:1.5;box-shadow:0 10px 30px rgba(0,0,0,.5)';
    var size = mb >= 1024 ? (mb / 1024) + ' GB' : mb + ' MB';
    var b = document.createElement('b'); b.textContent = '"' + name + '" is bigger than ' + size + ', the most this page can upload.';
    var p = document.createElement('div'); p.style.marginTop = '6px';
    p.textContent = 'Use SFTP for big files (WinSCP or FileZilla; the address and username are under Settings, "SFTP details"). If the file is online, press "URL Download" on this page and paste its link (a Google Drive or Dropbox share link works too): the server downloads it itself, at any size.';
    var x = document.createElement('button'); x.type = 'button'; x.textContent = '×'; x.setAttribute('aria-label', 'Close');
    x.style.cssText = 'position:absolute;top:6px;right:10px;background:none;border:0;color:inherit;font-size:22px;cursor:pointer';
    x.onclick = function () { box.remove(); };
    box.appendChild(x); box.appendChild(b); box.appendChild(p);
    document.body.appendChild(box);
    setTimeout(function () { box.remove(); }, 30000);
  }
  function check(files) {
    var id = server();
    if (!id || !files || !files.length) return;
    limitFor(id).then(function (mb) {
      if (!mb) return;
      for (var i = 0; i < files.length; i++) {
        if (files[i].size > mb * 1024 * 1024) { say(files[i].name, mb); return; }
      }
    });
  }
  document.addEventListener('change', function (e) { var t = e.target; if (t && t.type === 'file') check(t.files); }, true);
  window.addEventListener('drop', function (e) { check(e.dataTransfer && e.dataTransfer.files); }, true);
})();
</script>
JS;
        $js .= <<<'JS'
<script>
(function () {
  // version 2.13: "Share log" at the right end of the command box on a server's Console page
  // (OrionHostingLogs.php). One press uploads the log and shows a link to copy.
  var box = null;
  function server() { var m = location.pathname.match(/^\/server\/([0-9a-f]{8})\/?$/); return m ? m[1] : null; }
  function xsrf() { var m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/); return m ? decodeURIComponent(m[1]) : ''; }
  function el(tag, css, text) { var x = document.createElement(tag); if (css) x.style.cssText = css; if (text) x.textContent = text; return x; }
  function close() { if (box) { box.remove(); box = null; } }
  function btn(text, main) {
    var b = el('button', 'font:inherit;font-size:13px;font-weight:600;padding:7px 14px;border-radius:7px;cursor:pointer;border:1px solid ' + (main ? '#2563eb;background:#2563eb;color:#fff' : '#374151;background:transparent;color:#e5e7eb'), text);
    b.type = 'button';
    return b;
  }
  function open(holder) {
    close();
    box = el('div', 'position:absolute;right:0;bottom:calc(100% + 10px);z-index:60;width:min(380px,calc(100vw - 32px));background:#111827;color:#f3f4f6;border:1px solid #374151;border-radius:10px;padding:14px 16px;font-size:14px;line-height:1.5;box-shadow:0 12px 32px rgba(0,0,0,.55);text-align:left');
    box.setAttribute('role', 'dialog');
    ask();
    holder.appendChild(box);
  }
  function ask() {
    box.textContent = '';
    box.appendChild(el('b', 'display:block;margin-bottom:4px', 'Share this server’s log?'));
    box.appendChild(el('div', 'opacity:.8;font-size:13px', 'You get a link to send to a friend, to support or to an AI. Anyone with the link can read the log. IP addresses and bot tokens are hidden first. A Minecraft log is uploaded to mclo.gs, a public log site.'));
    var row = el('div', 'display:flex;gap:8px;margin-top:12px');
    var yes = btn('Get link', true), no = btn('Cancel', false);
    yes.onclick = send; no.onclick = close;
    row.appendChild(yes); row.appendChild(no); box.appendChild(row);
  }
  function send() {
    var id = server();
    if (!id) return close();
    box.textContent = '';
    box.appendChild(el('div', 'opacity:.85', 'Uploading the log…'));
    var go = xsrf() ? Promise.resolve() : fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' });
    go.then(function () {
      return fetch('/api/client/extensions/orion-hosting/servers/' + id + '/log', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf() }, body: '{}' });
    }).then(function (r) {
      return r.json().catch(function () { return null; }).then(function (d) {
        if (!r.ok || !d || !d.url) throw new Error((d && d.errors && d.errors[0] && d.errors[0].detail) || (d && d.message) || 'The log could not be shared just now (' + r.status + ').');
        return d;
      });
    }).then(done, function (e) {
      if (!box) return;
      box.textContent = '';
      box.appendChild(el('b', 'display:block;margin-bottom:4px;color:#fca5a5', 'That did not work'));
      box.appendChild(el('div', 'opacity:.85;font-size:13px', e.message));
      var row = el('div', 'display:flex;gap:8px;margin-top:12px'); var again = btn('Try again', true), no = btn('Close', false);
      again.onclick = send; no.onclick = close; row.appendChild(again); row.appendChild(no); box.appendChild(row);
    });
  }
  function done(d) {
    if (!box) return;
    box.textContent = '';
    box.appendChild(el('b', 'display:block;margin-bottom:6px', 'Your log link'));
    var input = el('input', 'width:100%;box-sizing:border-box;font:13px ui-monospace,Consolas,monospace;padding:8px 10px;border-radius:7px;border:1px solid #374151;background:#0b0f17;color:#f3f4f6');
    input.readOnly = true; input.value = d.url; input.onfocus = function () { input.select(); };
    box.appendChild(input);
    box.appendChild(el('div', 'opacity:.7;font-size:12px;margin-top:6px', (d.where === 'mclo.gs' ? 'Uploaded to mclo.gs.' : 'Kept on our own log page for ' + (d.days || 30) + ' days.') + ' ' + d.lines + ' lines' + (d.source === 'console' ? ' (the last lines of the console).' : '.')));
    var row = el('div', 'display:flex;gap:8px;margin-top:12px');
    var copy = btn('Copy link', true), see = btn('Open', false), no = btn('Close', false);
    copy.onclick = function () {
      var ok = function () { copy.textContent = 'Copied'; setTimeout(function () { copy.textContent = 'Copy link'; }, 1400); };
      if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(d.url).then(ok, function () { input.focus(); });
      else { input.focus(); try { document.execCommand('copy'); ok(); } catch (e) {} }
    };
    see.onclick = function () { window.open(d.url, '_blank', 'noopener'); };
    no.onclick = close;
    row.appendChild(copy); row.appendChild(see); row.appendChild(no); box.appendChild(row);
  }
  function add() {
    if (!server()) return;
    var input = document.querySelector('input[aria-label="Console command input."]');
    if (!input || !input.parentElement || input.parentElement.querySelector('[data-orion-share-log]')) return;
    var holder = input.parentElement;
    if (getComputedStyle(holder).position === 'static') holder.style.position = 'relative';
    var b = document.createElement('button');
    b.type = 'button';
    b.setAttribute('data-orion-share-log', '1');
    b.setAttribute('aria-label', 'Share log');
    b.title = 'Share log: get a link to this server’s log';
    b.style.cssText = 'position:absolute;right:8px;top:50%;transform:translateY(-50%);z-index:5;display:flex;align-items:center;gap:6px;background:transparent;border:0;color:inherit;opacity:.65;cursor:pointer;padding:6px 8px;border-radius:6px;font:inherit;font-size:12px';
    b.innerHTML = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7.07 0l3-3a5 5 0 0 0-7.07-7.07l-1.5 1.5"/><path d="M14 11a5 5 0 0 0-7.07 0l-3 3a5 5 0 0 0 7.07 7.07l1.5-1.5"/></svg><span>Share log</span>';
    b.onmouseenter = function () { b.style.opacity = '1'; };
    b.onmouseleave = function () { b.style.opacity = '.65'; };
    b.onclick = function (ev) { ev.preventDefault(); ev.stopPropagation(); if (box) close(); else open(holder); };
    holder.appendChild(b);
    var small = window.innerWidth < 520;
    if (small) b.lastChild.style.display = 'none';
    input.style.paddingRight = small ? '44px' : '120px';
  }
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
  document.addEventListener('mousedown', function (e) { if (box && !box.contains(e.target) && !(e.target.closest && e.target.closest('[data-orion-share-log]'))) close(); });
  var waiting = false;
  new MutationObserver(function () {
    if (waiting) return;
    waiting = true;
    requestAnimationFrame(function () { waiting = false; if (box && !document.body.contains(box)) box = null; add(); });
  }).observe(document.documentElement, { childList: true, subtree: true });
  add();
})();
</script>
JS;
        $view->getFactory()->startSection('below-container', new \Illuminate\Support\HtmlString($js));
    });
}

try {
    if (class_exists(\Filament\Navigation\NavigationItem::class)) {
        \Filament\Facades\Filament::getPanel('admin')->navigationItems([
            \Filament\Navigation\NavigationItem::make('Hosting')
                ->url(OrionHostingAdmin::URL)
                ->icon('tabler-building-store')
                ->sort(-5),
        ]);
    }
} catch (\Throwable) {
    // the owner's page still opens at /admin/extensions/orion-hosting
}

\Illuminate\Support\Facades\Event::listen(\App\Events\Server\Deleting::class, function ($event): void {
    try {
        OrionHosting::forget($event->server);
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::warning('orion-hosting: could not take a deleted server off its plan: '.$e->getMessage());
    }
});

// version 2.5: a Discord line when an owner account logs in from somewhere new (OrionHostingWatch.php)
\Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, function ($event): void {
    if ($event->user instanceof \App\Models\User) {
        OrionHostingWatch::login($event->user);
    }
});

if (app()->runningInConsole()) {
    $orionHostingJobs = function (\Illuminate\Console\Scheduling\Schedule $schedule): void {
        $schedule->call(function (): void {
            try {
                OrionHosting::sample();
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('orion-hosting: status check failed: '.$e->getMessage());
            }
        })->everyFiveMinutes()->name('orion-hosting-status')->withoutOverlapping(4);
        $schedule->call(function (): void {
            try {
                OrionHosting::lifecycle();
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('orion-hosting: renew check failed: '.$e->getMessage());
            }
            try {
                // the country list behind the prices: fetched when missing or over a month old
                OrionHosting::geoRefresh();
                OrionHostingProxy::sweep();      // version 2.6: own domains still waiting for their record
                OrionHostingLogs::sweep();       // version 2.13: shared logs older than 30 days
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('orion-hosting: country list check failed: '.$e->getMessage());
            }
        })->everyFifteenMinutes()->name('orion-hosting-renew')->withoutOverlapping(14);
        $schedule->call(function (): void {
            try {
                OrionHostingCare::watch();      // crashes, daily backups, usage samples (version 1.9)
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('orion-hosting: server watch failed: '.$e->getMessage());
            }
        })->everyTwoMinutes()->name('orion-hosting-watch')->withoutOverlapping(10);
        $schedule->call(function (): void {
            try {
                OrionHostingPay::sweep();      // online payments whose window was closed early (version 2.0)
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('orion-hosting: payment check failed: '.$e->getMessage());
            }
        })->everyThreeMinutes()->name('orion-hosting-pay')->withoutOverlapping(10);
    };
    if (app()->resolved(\Illuminate\Console\Scheduling\Schedule::class)) {
        $orionHostingJobs(app(\Illuminate\Console\Scheduling\Schedule::class));
    } else {
        app()->afterResolving(\Illuminate\Console\Scheduling\Schedule::class, $orionHostingJobs);
    }
}
