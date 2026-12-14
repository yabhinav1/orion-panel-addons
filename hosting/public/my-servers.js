// Orion Hosting: the "My servers" page (/my-servers). Plain JavaScript, no build step.
//
// This is where a member gets a server, renews it, upgrades it and pays, outside the panel.
// The panel itself is only for running the server (console, files, backups).
//
//   - not logged in: you are sent to the website's log in page (/login) and come back here
//   - a free server may need a connected Discord / Google account: a box with "Connect" buttons
//   - your servers on a plan: good until, Renew, Upgrade, "Open in the panel"
//   - your orders: how to pay (the owner's ways to pay for your country, a UPI code for India)
//     and a field for the payment number
//   - a new server: pick a plan, name it, pick the type; free is made at once, paid is an order
//   - no stock numbers; a sold-out plan says "Sold out" with "Tell me when it is back", and a plan
//     that sells out while the form is filled in asks the same in a pop-up
//   - a VPS (a whole machine the owner sets up by hand after the order is paid): ordered here
//     like a paid server; its address, login name and password show here once it is ready
//   - paying for several months at once and a discount code: on a new paid order and on a renewal,
//     with the amount worked out by the panel before the order is placed
//   - a server that is asleep because nobody was online says so
//   - "Invite a friend": your own link, and how many came through it
//   - Manage also shows the last 24 hours of memory and CPU, and (owner, server on a plan) the switches
//     "Start again after a crash", "Daily backup", "Public page", and "Give it to someone"
//   - servers another member offered to you (Accept / Decline), and "Need help?" (tickets)
//
// Everything typed by people is put on the page as text, never as HTML.

(function () {
    'use strict';

    var API = '/api/client/extensions/orion-hosting';
    var mine = document.getElementById('mine');
    var shop = document.getElementById('shop');
    var shopLayer = document.getElementById('shop-layer');
    if (!mine || !shop) return;

    var state = {
        data: null, guest: false, error: '', good: null, busy: false,
        kind: 'minecraft', planId: null, name: '', type: '', note: '', os: '',
        refs: {}, upgrades: {}, shown: {},
        months: 1, code: '', quote: null, quoteFor: '', quoteBad: '', renewing: {}, specs: {},
        managing: {}, details: {}, shareWho: {}, manageError: {},
        care: {}, giveWho: {}, storeForm: {}, deleteName: {}, ticket: { subject: '', server: '', body: '' }, replies: {}, openTicket: {},
    };

    // ---- talking to the panel
    function xsrf() {
        var m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
        return m ? decodeURIComponent(m[1]) : '';
    }
    function call(method, path, body) {
        var ready = method === 'GET' || xsrf() ? Promise.resolve() : fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' });
        return ready.then(function () {
            return fetch(API + (path || ''), {
                method: method,
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf() },
                body: body ? JSON.stringify(body) : undefined,
            });
        }).then(function (response) {
            return response.json().catch(function () { return null; }).then(function (data) {
                if (response.status === 401) { var e = new Error('login'); e.login = true; throw e; }
                if (!response.ok) {
                    var detail = data && data.errors && data.errors[0] && data.errors[0].detail;
                    throw new Error(detail || (data && data.message) || 'That did not work (' + response.status + '). Try again in a moment.');
                }
                return data;
            });
        });
    }

    // ---- building the page
    function el(tag, attrs) {
        var node = document.createElement(tag);
        for (var key in attrs || {}) {
            var value = attrs[key];
            if (value === null || value === undefined || value === false) continue;
            if (key === 'class') node.className = value;
            else if (key.slice(0, 2) === 'on') node.addEventListener(key.slice(2), value);
            else if (key === 'value') node.value = value;
            else if (value === true) node.setAttribute(key, '');
            else node.setAttribute(key, value);
        }
        for (var i = 2; i < arguments.length; i++) add(node, arguments[i]);
        return node;
    }
    function add(node, child) {
        if (child === null || child === undefined || child === false) return;
        if (Array.isArray(child)) { child.forEach(function (c) { add(node, c); }); return; }
        node.appendChild(typeof child === 'string' || typeof child === 'number' ? document.createTextNode(String(child)) : child);
    }
    function icon(name) {
        var from = document.getElementById('icon-' + name);
        return from ? from.content.cloneNode(true) : null;
    }
    function button(label, how, onclick, disabled) {
        return el('button', { type: 'button', class: 'btn ' + (how || ''), disabled: disabled || state.busy, onclick: onclick }, label);
    }
    var ORES = { minecraft: ['iron', 'gold', 'diamond', 'amethyst', 'emerald', 'redstone'], bot: ['redstone', 'diamond', 'gold', 'amethyst', 'emerald', 'iron'], vps: ['diamond', 'amethyst', 'emerald', 'gold', 'iron', 'redstone'] };
    function kindOf(plan) { return plan.kind === 'bot' || plan.kind === 'vps' ? plan.kind : 'minecraft'; }
    var BAND = { grass: '#5fbf4a', iron: '#e6c9a8', gold: '#f5c542', diamond: '#4fd6e0', amethyst: '#a86be0', emerald: '#2fc47a', redstone: '#e5484d' };

    // ---- every button goes through here: one thing at a time, then the lists are read again
    // came here through a member's invite link: the website left the code in a cookie
    function invitedBy() {
        var m = document.cookie.match(/(?:^|;\s*)orion_ref=([A-Za-z0-9]{4,12})/);
        return m ? m[1] : '';
    }
    function load() {
        var ref = invitedBy();
        return call('GET', ref ? '?ref=' + ref : '').then(function (fresh) {
            if (ref) document.cookie = 'orion_ref=; path=/; max-age=0; samesite=lax';
            state.data = fresh;
            state.guest = false;
            return fresh;
        }).catch(function (e) {
            if (e.login) { state.guest = true; state.data = null; } else { state.error = e.message; }
            return null;
        });
    }
    function run(work, after) {
        if (state.busy) return;
        state.busy = true; state.error = ''; state.good = null;
        draw();
        work().then(function (result) {
            if (after) after(result);
            return load();
        }).catch(function (e) {
            if (e.login) state.guest = true; else state.error = e.message;
        }).then(function () {
            state.busy = false;
            draw();
            if (state.next) { var next = state.next; state.next = null; setTimeout(next, 50); return; }      // e.g. the "just sold out" question
            if (state.good || state.error) window.scrollTo({ top: 0, behavior: 'smooth' });
        });
    }
    function ordered(result) {
        if (result && result.renewed) return 'Renewed until ' + result.until + '.';
        if (result && result.free && result.approved) return 'Accepted. Your machine is being made, this takes a few minutes. You get a mail with the login as soon as it is ready.';
        if (result && result.free) return 'Request #' + result.order + ' is sent. We read it by hand, usually within a day, and mail you either way.';
        return 'Order #' + result.order + ' is placed. How to pay is shown under "Orders" below, and we sent it to your mail too.';
    }

    // ---- several months at once, and a discount code
    function hasDeals(data) { return (data.periods || []).length > 1 || !!data.codes; }
    // The row with "Pay for" and "Code". `into` holds what was picked: { months, code }.
    function dealRow(data, into, changed) {
        var periods = data.periods || [];
        return el('div', { class: 'deal' },
            periods.length > 1 ? [
                el('span', null, 'Pay for'),
                el('select', { 'aria-label': 'How many months to pay for', disabled: state.busy, onchange: function (e) { into.months = Number(e.target.value) || 1; if (changed) changed(); draw(); } },
                    periods.map(function (p) {
                        return el('option', { value: String(p.months), selected: Number(into.months || 1) === p.months },
                            (p.months === 1 ? '1 month' : p.months + ' months') + (p.percent > 0 ? ' (' + p.percent + '% off)' : ''));
                    }))] : null,
            data.codes ? el('input', { type: 'text', maxlength: 40, placeholder: 'Code (optional)', 'aria-label': 'Discount code', autocomplete: 'off', spellcheck: 'false',
                value: into.code || '', disabled: state.busy, oninput: function (e) { into.code = e.target.value.trim(); if (changed) changed(); } }) : null);
    }
    // What the picked period and code come to. Asked from the panel, shown under the form without
    // drawing the page again (that would take the cursor out of the code field).
    var quoteTimer = null;
    function specBody(plan, body) {
        if (plan.custom) { var s = specOf(plan); body.memory = s.memory; body.disk = s.disk; body.cpu = s.cpu; }
        return body;
    }
    function quoteKey(plan) {
        var s = plan.custom ? specOf(plan) : null;
        return plan.id + '|' + (state.months || 1) + '|' + (state.code || '') + (s ? '|' + s.memory + ',' + s.disk + ',' + s.cpu : '');
    }
    function paintQuote() {
        var line = document.getElementById('quote-line');
        if (!line) return;
        line.textContent = '';
        if (state.quoteBad) { line.className = 'quote bad'; add(line, state.quoteBad); return; }
        line.className = 'quote';
        var q = state.quote;
        if (!q) return;
        add(line, ['To pay: ', el('b', null, q.amount), q.saved ? [' ', el('s', null, q.full)] : null, ' for ' + q.days + ' days',
            q.lines && q.lines.length ? ' (' + q.lines.join(', ') + ')' : '']);
    }
    function askQuote(plan) {
        var key = quoteKey(plan);
        if (state.quoteFor === key) return;
        state.quoteFor = key; state.quote = null; state.quoteBad = '';
        paintQuote();
        clearTimeout(quoteTimer);
        if ((state.months || 1) === 1 && !state.code) return;      // one month, no code: the price on the plan
        quoteTimer = setTimeout(function () {
            call('POST', '/quote', specBody(plan, { plan: plan.id, months: state.months || 1, code: state.code || '' })).then(function (q) {
                if (state.quoteFor !== key) return;
                state.quote = q; paintQuote();
            }).catch(function (e) {
                if (state.quoteFor !== key) return;
                state.quoteBad = e.login ? '' : e.message; paintQuote();
            });
        }, 500);
    }
    // "Renew" on a paid server or VPS: with periods or codes it first opens a small row.
    function renewRow(data, key, path, done) {
        var into = state.renewing[key];
        if (!into) return null;
        return el('div', { class: 'deal' },
            dealRow(data, into).childNodes.length ? Array.prototype.slice.call(dealRow(data, into).childNodes) : null,
            button('Place renewal order', 'main', function () {
                run(function () { return call('POST', path, { months: into.months || 1, code: into.code || '' }); }, function (result) {
                    delete state.renewing[key];
                    done(result);
                });
            }),
            button('Not now', '', function () { delete state.renewing[key]; draw(); }));
    }

    function inviteBox(inv) {
        var field = el('input', { type: 'text', readonly: true, value: inv.link, 'aria-label': 'Your invite link', onfocus: function (e) { e.target.select(); } });
        var facts = [];
        if (inv.joined) facts.push(inv.joined + (inv.joined === 1 ? ' friend' : ' friends') + ' joined through your link, ' + inv.counted + ' counted so far.');
        if (inv.waiting) facts.push('You have ' + inv.waiting + ' extra days waiting. They are added to your next server.');
        return el('div', { class: 'panel invite' },
            el('h3', null, 'Invite a friend'),
            el('p', null, inv.text),
            el('div', { class: 'link' }, field,
                el('button', { type: 'button', class: 'btn', onclick: function (e) {
                    var said = function () { e.target.textContent = 'Copied'; setTimeout(function () { e.target.textContent = 'Copy link'; }, 1600); };
                    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(inv.link).then(said, function () { field.select(); });
                    else { field.select(); try { document.execCommand('copy'); said(); } catch (x) { /* the link is selected: copy by hand */ } }
                } }, 'Copy link')),
            facts.length ? el('p', { class: 'facts' }, facts.join(' ')) : null);
    }

    // ---- "Manage": how the server is doing, Start / Restart / Stop, and (owner) sharing
    var STATE = { running: 'Running', starting: 'Starting', stopping: 'Stopping', offline: 'Stopped', asleep: 'Asleep', suspended: 'Suspended', installing: 'Installing', unreachable: 'Machine not answering', unknown: 'Unknown' };
    function loadDetails(id) {
        return call('GET', '/servers/' + id + '/details').then(function (d) { state.details[id] = d; state.manageError[id] = ''; draw(); })
            .catch(function (e) { state.manageError[id] = e.message; draw(); });
    }
    var refresh = null;
    function toggleManage(id) {
        state.managing[id] = !state.managing[id];
        if (state.managing[id]) { loadDetails(id); loadCare(id); }
        clearInterval(refresh);
        refresh = setInterval(function () {
            var open = Object.keys(state.managing).filter(function (k) { return state.managing[k]; });
            if (!open.length || document.hidden || state.busy) return;
            open.forEach(function (k) { call('GET', '/servers/' + k + '/details').then(function (d) { state.details[k] = d; paintManage(k); }).catch(function () {}); });
        }, 8000);
        draw();
    }
    // ---- the last 24 hours, the switches, giving it away (GET /servers/ID/care)
    function loadCare(id) {
        return call('GET', '/servers/' + id + '/care').then(function (c) { state.care[id] = c; draw(); }).catch(function () {});
    }
    var SVG = 'http://www.w3.org/2000/svg';
    function svg(tag, attrs) {
        var node = document.createElementNS(SVG, tag);
        for (var key in attrs) node.setAttribute(key, attrs[key]);
        for (var i = 2; i < arguments.length; i++) if (arguments[i]) node.appendChild(arguments[i]);
        return node;
    }
    function graph(u) {
        var pts = u.points || [];
        if (pts.length < 2) return el('p', { class: 'say' }, 'The graph fills in over the next hours: a point every 10 minutes.');
        var start = u.now - 86400;
        var line = function (pick, top, colour) {
            return svg('polyline', { fill: 'none', stroke: colour, 'stroke-width': '2', 'vector-effect': 'non-scaling-stroke', points: pts.map(function (p) {
                return (Math.max(0, p[0] - start) / 86400 * 600).toFixed(1) + ',' + (87 - Math.min(1, pick(p) / top) * 84).toFixed(1);
            }).join(' ') });
        };
        var peak = function (i) { return Math.max.apply(null, pts.map(function (p) { return p[i]; })); };
        return [
            svg('svg', { class: 'spark', viewBox: '0 0 600 90', preserveAspectRatio: 'none', role: 'img', 'aria-label': 'Memory and CPU over the last 24 hours' },
                line(function (p) { return p[2]; }, Math.max(1, u.memory_max), '#7c4dcc'),
                line(function (p) { return p[1]; }, Math.max(100, u.cpu_max), '#178a9a')),
            el('p', { class: 'key' }, el('i', { style: 'background:#7c4dcc' }), el('span', null, 'Memory, highest ' + peak(2) + ' of ' + u.memory_max + ' MB'),
                el('i', { style: 'background:#178a9a' }), el('span', null, 'CPU, highest ' + peak(1) + '%')),
        ];
    }
    function careBlock(id) {
        var c = state.care[id];
        if (!c) return null;
        var parts = [el('div', { class: 'graph' }, el('h4', null, 'Last 24 hours'), graph(c.usage))];
        if (c.role !== 'owner' || !c.on_plan) return parts;
        var opt = function (key, show, title, text) {
            if (!show) return null;
            return el('div', { class: 'opt' },
                el('div', null, el('b', null, title), el('small', null, text)),
                button(c[key] ? 'On' : 'Off', c[key] ? 'main' : '', function () {
                    var body = {}; body[key] = c[key] ? 0 : 1;
                    run(function () { return call('POST', '/servers/' + id + '/care', body); }, function () { state.good = title + (body[key] ? ' is on.' : ' is off.'); loadCare(id); });
                }));
        };
        parts.push(el('div', { class: 'care' },
            el('h4', null, 'Looking after it'),
            c.crash_line ? el('p', { class: 'line bad' }, c.crash_line) : null,
            opt('auto_restart', c.crash_on, 'Start again after a crash', 'If it keeps crashing and stays off, we start it again (a few times an hour at most) and mail you. A server you stop yourself stays off.'),
            opt('daily_backup', c.backup_on, 'Daily backup', c.backup_line + (c.backup_places ? ' It uses one of your ' + c.backup_places + ' backup places. Only the oldest daily backup is ever replaced, never your own.' : '')),
            opt('public_page', c.public_on, 'Public page', c.public_page
                ? ['Anyone with this link sees if it is online, who is playing and the address: ', el('a', { href: c.public_link, target: '_blank', rel: 'noopener' }, c.public_link)]
                : 'Off: the link shows nothing.')));
        parts.push(storeBlock(id, c));
        if (c.gift_on) {
            parts.push(el('div', { class: 'give' },
                el('h4', null, 'Give it to someone'),
                c.gift
                    ? [el('p', { class: 'say' }, 'Offered to ' + c.gift.to + ' until ' + c.gift.until + '. It moves to them when they accept.'),
                        button('Take the offer back', 'red', function () {
                            run(function () { return call('POST', '/servers/' + id + '/give/cancel'); }, function () { state.good = 'Offer taken back.'; loadCare(id); });
                        })]
                    : [el('p', { class: 'say' }, 'It becomes theirs when they accept: they renew it from then on, and you can no longer open it. Shares end.'),
                        el('div', { class: 'add' },
                            el('input', { type: 'text', maxlength: 191, placeholder: 'Their username or email', 'aria-label': 'Username or email to give it to', value: state.giveWho[id] || '', disabled: state.busy, oninput: function (e) { state.giveWho[id] = e.target.value; } }),
                            button('Offer it', '', function () {
                                var who = (state.giveWho[id] || '').trim();
                                if (!who) { state.error = 'Type their username or email first.'; draw(); return; }
                                if (!window.confirm('Offer this server to ' + who + '? If they accept, it is theirs.')) return;
                                run(function () { return call('POST', '/servers/' + id + '/give', { who: who }); }, function (r) { state.good = 'Offered to ' + r.username + '. They got a mail and have 3 days to accept.'; state.giveWho[id] = ''; loadCare(id); });
                            }))]));
        }
        // ---- deleting it (owner, server on a plan): type its name to confirm
        var d = state.details[id];
        var serverName = d ? d.name : '';
        parts.push(el('div', { class: 'give danger' },
            el('h4', null, 'Delete this server'),
            el('p', { class: 'say' }, 'Deletes it right away, with its files and world. This cannot be undone.'
                + (c.paid ? ' Days left on it are not paid back.' : ' Its free place goes back, so you can make a new free server later.')
                + ' Want to keep the world? Make a backup and download it first.'),
            el('div', { class: 'add' },
                el('input', { type: 'text', maxlength: 191, placeholder: serverName ? 'Type "' + serverName + '" to confirm' : 'Type the server name to confirm', 'aria-label': 'Type the server name to confirm', autocomplete: 'off', value: state.deleteName[id] || '', disabled: state.busy, oninput: function (e) { state.deleteName[id] = e.target.value; } }),
                button('Delete forever', 'red', function () {
                    var typed = (state.deleteName[id] || '').trim();
                    if (!serverName || typed.toLowerCase() !== serverName.trim().toLowerCase()) { state.error = 'Type the server\'s name exactly as it is shown to delete it.'; draw(); window.scrollTo({ top: 0, behavior: 'smooth' }); return; }
                    if (!window.confirm('Delete "' + serverName + '" with all its files? This cannot be undone.')) return;
                    run(function () { return call('POST', '/servers/' + id + '/delete', { name: typed }); }, function (r) {
                        state.good = '"' + r.name + '" is deleted.';
                        state.managing[id] = false; state.deleteName[id] = ''; delete state.details[id]; delete state.care[id];
                    });
                }))));
        return parts;
    }
    // ---- where backups go: our storage, or the member's own bucket / Google Drive (OrionHostingStore.php)
    var STORE_HOSTS = {
        'Backblaze B2': 's3.us-west-004.backblazeb2.com', 'Cloudflare R2': 'ACCOUNT_ID.r2.cloudflarestorage.com', 'Amazon S3': 's3.ap-south-1.amazonaws.com',
        'Wasabi': 's3.ap-southeast-1.wasabisys.com', 'DigitalOcean Spaces': 'blr1.digitaloceanspaces.com', 'Oracle': 'NAMESPACE.compat.objectstorage.ap-mumbai-1.oraclecloud.com',
    };
    function storeBlock(id, c) {
        var s = c.store;
        var hint = el('p', { class: 'say' }, 'A copy on your own computer: open the panel, Backups, then Download on any backup. Or Files: tick everything, Archive, then download the .tar.gz.');
        if (!s || !s.on) return el('div', { class: 'care' }, el('h4', null, 'Where backups go'), hint);
        var form = state.storeForm[id] || (state.storeForm[id] = { open: false, provider: 'Backblaze B2', endpoint: '', region: '', bucket: '', folder: '', key_id: '', secret: '', keep: s.keep || 3 });
        var field = function (key, label, attrs) {
            return el('label', { class: 'field' }, el('span', null, label), el('input', Object.assign({ type: 'text', value: form[key], disabled: state.busy, oninput: function (e) { form[key] = e.target.value; } }, attrs || {})));
        };
        var connectForm = form.open ? el('div', { class: 'storeform' },
            el('label', { class: 'field' }, el('span', null, 'Provider'), el('select', { disabled: state.busy, onchange: function (e) { form.provider = e.target.value; draw(); } },
                s.providers.map(function (p) { return el('option', { value: p, selected: p === form.provider }, p); }))),
            field('endpoint', 'Address (S3 endpoint)', { placeholder: STORE_HOSTS[form.provider] || '', maxlength: 200, autocomplete: 'off' }),
            field('bucket', 'Bucket name', { maxlength: 63, autocomplete: 'off' }),
            field('folder', 'Folder in the bucket (empty = orion-backups)', { maxlength: 100, autocomplete: 'off' }),
            field('key_id', 'Key ID', { maxlength: 128, autocomplete: 'off', spellcheck: 'false' }),
            field('secret', 'Secret key', { type: 'password', maxlength: 256, autocomplete: 'new-password' }),
            field('region', 'Region (empty = worked out from the address)', { maxlength: 40, autocomplete: 'off' }),
            el('p', { class: 'say' }, 'Make a key that can only reach this one bucket, with read, write and delete. We test it by writing and deleting a small file. Your key is stored encrypted and never shown again.'),
            el('div', { class: 'power' },
                button('Save and test', 'main', function () {
                    run(function () {
                        return call('POST', '/servers/' + id + '/store/s3', { endpoint: form.endpoint, region: form.region, bucket: form.bucket, folder: form.folder, key_id: form.key_id, secret: form.secret, keep: form.keep });
                    }, function () { state.good = 'Connected. Backups of this server now go to your bucket.'; state.storeForm[id] = null; loadCare(id); });
                }),
                button('Cancel', '', function () { form.open = false; draw(); }))) : null;
        var keepPick = el('select', { 'aria-label': 'How many copies to keep', disabled: state.busy, onchange: function (e) {
            var keep = Number(e.target.value);
            run(function () { return call('POST', '/servers/' + id + '/store/set', { keep: keep }); }, function () { state.good = 'Keeping the newest ' + keep + '.'; loadCare(id); });
        } }, [1, 2, 3, 5, 7, 10].map(function (n) { return el('option', { value: n, selected: n === s.keep }, String(n)); }));

        var body;
        if (!s.kind) {
            body = [
                el('p', { class: 'say' }, 'Backups go to our storage now (daily ones up to 8 GB). Send them to a place of your own instead: any size, kept as long as you like.'),
                form.open ? null : el('div', { class: 'power' },
                    s.drive ? button('Connect Google Drive', 'main', function () {
                        run(function () { return call('GET', '/servers/' + id + '/store/drive'); }, function (r) { if (r && r.url) window.location.href = r.url; });
                    }) : null,
                    button('Connect a bucket (S3)', s.drive ? '' : 'main', function () { form.open = true; draw(); })),
                connectForm,
            ];
        } else {
            body = [
                el('div', { class: 'opt' },
                    el('div', null, el('b', null, s.use_own ? 'My own storage' : 'Our storage'),
                        el('small', null, s.use_own ? 'Daily backups go to ' + s.label + '.' : 'Your storage is connected (' + s.label + ') but daily backups go to ours.')),
                    button(s.use_own ? 'Use ours' : 'Use mine', s.use_own ? '' : 'main', function () {
                        var own = s.use_own ? 0 : 1;
                        run(function () { return call('POST', '/servers/' + id + '/store/set', { use_own: own }); }, function () { state.good = own ? 'Daily backups now go to your own storage.' : 'Daily backups now go to our storage.'; loadCare(id); });
                    })),
                s.last ? el('p', { class: 'line' + (/^Not sent/.test(s.last) ? ' bad' : '') }, s.last) : null,
                el('div', { class: 'power' },
                    button(s.busy ? 'Sending...' : 'Back up now', 'main', function () {
                        run(function () { return call('POST', '/servers/' + id + '/store/now'); }, function () { state.good = 'A backup is on its way to your storage. It takes a few minutes; this box shows when it is there.'; loadCare(id); });
                    }, s.busy),
                    el('label', { class: 'keep' }, el('span', null, 'Keep the newest'), keepPick),
                    button('Disconnect', 'red', function () {
                        if (!window.confirm('Stop sending backups to ' + s.label + '? The copies already there stay yours.')) return;
                        run(function () { return call('POST', '/servers/' + id + '/store/remove'); }, function () { state.good = 'Disconnected. Backups go to our storage again.'; loadCare(id); });
                    })),
                s.jobs.length ? el('ul', { class: 'jobs' }, s.jobs.map(function (j) {
                    var what = j.state === 'done' ? 'sent' + (j.size ? ', ' + j.size : '') : j.state === 'failed' ? 'failed' + (j.note ? ': ' + j.note : '') : j.state === 'working' ? 'sending now' : 'waiting';
                    return el('li', { class: j.state === 'failed' ? 'bad' : '' }, el('b', null, j.when), ' ' + j.why + ': ' + what);
                })) : null,
                el('p', { class: 'say' }, 'Up to ' + s.max_gb + ' GB. Only our own backup files there are ever deleted (the oldest, past the number you keep). Backups you make in the panel still go to our storage.'),
            ];
        }
        return el('div', { class: 'care store' }, el('h4', null, 'Where backups go'), body, hint);
    }
    function manageButton(id) {
        return button(state.managing[id] ? 'Close' : 'Manage', '', function () { toggleManage(id); });
    }
    function bar(used, max, unit) {
        var pct = max > 0 ? Math.min(100, Math.round(used / max * 100)) : 0;
        return el('div', { class: 'meter' }, el('i', { style: 'width:' + pct + '%' }), el('span', null, used + (max > 0 ? ' / ' + max : '') + ' ' + unit));
    }
    function manageInner(id) {
        var d = state.details[id];
        if (state.manageError[id]) return [el('p', { class: 'line bad' }, state.manageError[id])];
        if (!d) return [el('p', { class: 'line' }, 'Loading...')];
        var power = function (signal) {
            run(function () { return call('POST', '/servers/' + id + '/power', { signal: signal }); }, function () {
                state.good = signal === 'stop' ? 'Stopping "' + d.name + '".' : signal === 'restart' ? 'Restarting "' + d.name + '".' : 'Starting "' + d.name + '". It takes a minute.';
                setTimeout(function () { loadDetails(id); }, 2500);
            });
        };
        var running = d.state === 'running' || d.state === 'starting';
        var parts = [
            el('div', { class: 'stats' },
                el('div', null, el('span', null, 'Status'), el('b', { class: 'st ' + d.state }, STATE[d.state] || d.state), d.uptime ? el('small', null, 'up ' + d.uptime) : null),
                el('div', null, el('span', null, 'Memory'), bar(d.memory_used, d.memory_max, 'MB')),
                el('div', null, el('span', null, 'CPU'), bar(d.cpu, d.cpu_max, '%')),
                el('div', null, el('span', null, 'Storage'), bar(d.disk_used, d.disk_max, 'MB'))),
            d.address ? el('p', { class: 'addr' }, 'Address: ', el('b', { class: 'pick' }, d.address)) : null,
            el('div', { class: 'power' },
                button('Start', 'main', function () { power('start'); }, !d.can_power || running),
                button('Restart', '', function () { power('restart'); }, !d.can_power || !running),
                button('Stop', 'red', function () { power('stop'); }, !d.can_power || !running),
                d.role === 'owner' ? el('a', { class: 'btn', href: '/server/' + id, target: '_blank', rel: 'noopener' }, 'Console and files') : null),
            careBlock(id),
        ];
        if (d.role === 'owner') {
            parts.push(el('div', { class: 'share' },
                el('h4', null, 'Shared with'),
                el('p', { class: 'say' }, 'They see it on their My servers: they can renew it and start or stop it. They do not see your email or its address, and cannot open the panel. Mails about it still come to you.'),
                d.shares.length ? el('ul', null, d.shares.map(function (s) {
                    return el('li', null, el('b', null, s.username), button('Remove', 'red', function () {
                        run(function () { return call('POST', '/servers/' + id + '/share/' + s.id + '/remove'); }, function () { state.good = 'Not shared with ' + s.username + ' any more.'; loadDetails(id); });
                    }));
                })) : el('p', { class: 'say' }, 'Nobody yet.'),
                d.shares.length < d.max_shares ? el('div', { class: 'add' },
                    el('input', { type: 'text', maxlength: 191, placeholder: 'Their username or email', 'aria-label': 'Username or email to share with', value: state.shareWho[id] || '', disabled: state.busy, oninput: function (e) { state.shareWho[id] = e.target.value; } }),
                    button('Share', 'main', function () {
                        var who = (state.shareWho[id] || '').trim();
                        if (!who) { state.error = 'Type their username or email first.'; draw(); return; }
                        run(function () { return call('POST', '/servers/' + id + '/share', { who: who }); }, function (r) { state.good = 'Shared with ' + r.username + '. They got a mail.'; state.shareWho[id] = ''; loadDetails(id); });
                    })) : null));
        } else {
            parts.push(el('div', { class: 'power' }, button('Leave this share', 'red', function () {
                if (!window.confirm('Remove "' + d.name + '" from your list? Only its owner can share it with you again.')) return;
                run(function () { return call('POST', '/servers/' + id + '/share/' + state.data.account.id + '/remove'); }, function () { state.good = 'Removed from your list.'; });
            })));
        }
        return parts;
    }
    function manageBox(id) {
        if (!state.managing[id]) return null;
        return el('div', { class: 'manage', id: 'manage-' + id }, manageInner(id));
    }
    // the numbers again without drawing the whole page (keeps what is typed in the fields)
    function paintManage(id) {
        var box = document.getElementById('manage-' + id);
        if (!box) return;
        var stats = box.querySelector('.stats');
        var fresh = el('div', null, manageInner(id)).querySelector('.stats');
        if (stats && fresh) stats.parentNode.replaceChild(fresh, stats);
    }

    function sharedCard(s) {
        var tone = s.state === 'suspended' ? 'bad' : s.state === 'due' ? 'due' : '';
        return el('div', { class: 'panel srv ' + tone },
            el('div', { class: 'row' },
                el('div', { class: 'who' },
                    el('b', null, s.name),
                    el('span', null, 'Shared by ' + s.owner + (s.plan ? ', ' + s.plan + ' plan' + (s.free ? ', free' : ', ' + s.price + ' a month') : ''))),
                s.state === 'suspended' ? el('span', { class: 'tag bad' }, 'Suspended') : s.sleep === 'asleep' ? el('span', { class: 'tag zz' }, 'Sleeping') : null,
                el('span', { class: 'sp' }),
                s.can_renew ? button(s.free ? 'Renew (free)' : 'Renew (' + s.price + ')', 'main', function () {
                    if (!s.free && hasDeals(state.data)) {
                        if (state.renewing[s.identifier]) delete state.renewing[s.identifier]; else state.renewing[s.identifier] = { months: 1, code: '' };
                        draw();
                        return;
                    }
                    run(function () { return call('POST', '/servers/' + s.identifier + '/renew'); }, function (result) {
                        state.good = result.renewed ? '"' + s.name + '" is renewed. Good until ' + result.until + '. ' + s.owner + ' got a mail.' : ordered(result);
                    });
                }) : null,
                manageButton(s.identifier)),
            s.line ? el('p', { class: 'line ' + tone }, s.line) : null,
            s.order_waiting ? el('p', { class: 'line' }, 'Your order #' + s.order_waiting + ' for this server is waiting. See "Orders" below.') : null,
            renewRow(state.data, s.identifier, '/servers/' + s.identifier + '/renew', function (result) { state.good = ordered(result); }),
            manageBox(s.identifier));
    }

    // ---- "Need help?": tickets
    var TSTATE = { open: 'Waiting for us', answered: 'Answered', closed: 'Closed' };
    function ticketCard(t) {
        var open = state.openTicket[t.id] !== undefined ? state.openTicket[t.id] : t.status === 'answered';
        return el('div', { class: 'tkt' },
            el('div', { class: 'row' },
                el('b', null, '#' + t.id + ' ' + t.subject),
                el('span', { class: 'tag' + (t.status === 'answered' ? ' ok' : '') }, TSTATE[t.status] || t.status),
                el('small', null, t.when),
                el('span', { class: 'sp' }),
                button(open ? 'Hide' : 'Show', '', function () { state.openTicket[t.id] = !open; draw(); })),
            open ? [
                t.server ? el('p', { class: 'say' }, 'Server: ' + t.server) : null,
                t.messages.map(function (m) { return el('div', { class: 'm' + (m.staff ? ' us' : '') }, el('small', null, (m.staff ? 'Us' : 'You') + ', ' + m.when), m.body); }),
                el('div', { class: 'newt' },
                    el('textarea', { rows: 3, maxlength: 3000, placeholder: t.status === 'closed' ? 'Write again to open it again' : 'Add something', 'aria-label': 'Reply to ticket ' + t.id, value: state.replies[t.id] || '', disabled: state.busy, oninput: function (e) { state.replies[t.id] = e.target.value; } }),
                    el('div', { class: 'row' },
                        button('Send', 'main', function () {
                            run(function () { return call('POST', '/tickets/' + t.id + '/reply', { body: state.replies[t.id] || '' }); }, function () { state.good = 'Sent.'; state.replies[t.id] = ''; state.openTicket[t.id] = true; });
                        }),
                        t.status !== 'closed' ? button('Close ticket', '', function () {
                            run(function () { return call('POST', '/tickets/' + t.id + '/close'); }, function () { state.good = 'Ticket closed.'; });
                        }) : null)),
            ] : null);
    }
    function helpBox(data) {
        var t = state.ticket;
        var servers = (data.servers || []).concat(data.others || [], data.shared || []);
        return el('div', { class: 'panel help', id: 'help' },
            el('h3', null, 'Need help?'),
            el('p', { class: 'say' }, 'Most answers are on the ', el('a', { href: '/help', target: '_blank', rel: 'noopener' }, 'help page'), '. Still stuck? Ask us here. We answer by mail and on this page.'),
            (data.tickets || []).map(ticketCard),
            el('div', { class: 'newt' },
                el('input', { type: 'text', maxlength: 120, placeholder: 'What is it about? For example: server does not start', 'aria-label': 'Ticket title', value: t.subject, disabled: state.busy, oninput: function (e) { t.subject = e.target.value; } }),
                servers.length ? el('select', { 'aria-label': 'Which server', disabled: state.busy, onchange: function (e) { t.server = e.target.value; } },
                    el('option', { value: '' }, 'No server in particular'),
                    servers.map(function (s) { return el('option', { value: s.identifier, selected: t.server === s.identifier }, s.name); })) : null,
                el('textarea', { rows: 4, maxlength: 3000, placeholder: 'What happened, and what did you try?', 'aria-label': 'Your question', value: t.body, disabled: state.busy, oninput: function (e) { t.body = e.target.value; } }),
                el('div', { class: 'row' }, button('Send', 'main', function () {
                    run(function () { return call('POST', '/tickets', { subject: t.subject, server: t.server, body: t.body }); }, function () {
                        state.good = 'Sent. We answer by mail and on this page.';
                        state.ticket = { subject: '', server: '', body: '' };
                    });
                }))));
    }

    // ---- parts
    function notes() {
        return [
            state.good ? el('div', { class: 'panel msg good', role: 'status' }, state.good) : null,
            state.error ? el('div', { class: 'panel msg bad', role: 'alert' }, state.error) : null,
        ];
    }

    // Not logged in: off to the website's log in page, and back here afterwards.
    function toLogin() {
        window.location.replace('/login?next=' + encodeURIComponent(window.location.pathname + window.location.search));
    }

    // The line on top: who is logged in, the way into the panel, log out.
    function whoBar(data) {
        var who = document.getElementById('who');
        if (!who) return;
        who.textContent = '';
        who.hidden = false;
        add(who, [
            el('span', null, 'Logged in as ', el('b', null, (data.account && data.account.name) || 'you')),
            el('span', { class: 'sp' }),
            el('a', { class: 'btn', href: '/', target: '_blank', rel: 'noopener' }, 'Open the panel'),
            button('Log out', '', function () {
                state.busy = true; draw();
                fetch('/auth/logout', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf() } })
                    .then(function () { window.location.href = '/login?msg=out'; })
                    .catch(function () { state.busy = false; state.error = 'Logging out did not work. Try again.'; draw(); });
            }),
        ]);
    }

    // A free server needs a connected Discord / Google account (the owner decides which).
    function connectBox(needs) {
        var names = needs.map(function (n) { return n.name; }).join(' and ');
        return el('div', { class: 'panel connect', id: 'connect' },
            el('h3', null, 'Connect ' + names + ' to get a free server'),
            el('p', null, 'One ' + (needs.length > 1 ? 'account of each' : names + ' account') + ' per person: that keeps free servers fair for everyone. It takes a few seconds, and we only see that the account is yours. Paid plans do not need it.'),
            el('div', { class: 'cta' }, needs.map(function (n) {
                return el('a', { class: 'btn main', href: n.url, onclick: function () { document.cookie = 'orion_site=1; path=/; max-age=1200; samesite=lax'; } }, 'Connect ' + n.name);
            })));
    }

    function serverCard(server) {
        var picked = state.upgrades[server.identifier];
        var chosen = server.upgrades.some(function (u) { return String(u.id) === picked; }) ? picked : server.upgrades.length ? String(server.upgrades[0].id) : '';
        var tone = server.state === 'suspended' ? 'bad' : server.state === 'due' ? 'due' : '';
        return el('div', { class: 'panel srv ' + tone },
            el('div', { class: 'row' },
                el('div', { class: 'who' },
                    el('b', null, server.name),
                    el('span', null, server.plan + ' plan' + (server.free ? ', free' : ', ' + server.price + ' a month') + (server.sleep === 'sleeps' ? ', sleeps while empty' : ''))),
                server.state === 'suspended' ? el('span', { class: 'tag bad' }, 'Suspended') : server.sleep === 'asleep' ? el('span', { class: 'tag zz' }, 'Sleeping') : null,
                el('span', { class: 'sp' }),
                server.can_renew ? button(server.free ? 'Renew (free)' : 'Renew (' + server.price + ')', 'main', function () {
                    if (!server.free && hasDeals(state.data)) {
                        // paid, and there are longer periods or codes: ask first
                        if (state.renewing[server.identifier]) delete state.renewing[server.identifier]; else state.renewing[server.identifier] = { months: 1, code: '' };
                        draw();
                        return;
                    }
                    run(function () { return call('POST', '/servers/' + server.identifier + '/renew'); }, function (result) {
                        state.good = result.renewed ? '"' + server.name + '" is renewed. Good until ' + result.until + '.' : ordered(result);
                    });
                }) : null,
                manageButton(server.identifier),
                el('a', { class: 'btn', href: '/server/' + server.identifier, target: '_blank', rel: 'noopener' }, 'Open in the panel')),
            server.line ? el('p', { class: 'line ' + tone }, server.line) : null,
            server.shares ? el('p', { class: 'line' }, 'Shared with ' + server.shares + (server.shares === 1 ? ' person' : ' people') + '.') : null,
            server.sleep === 'asleep' ? el('p', { class: 'line' }, 'Asleep because nobody was online. Nothing is lost. ' + (state.data.sleep_wake ? 'Join it in Minecraft to wake it (it takes about a minute), or press Start in the panel.' : 'Press Start in the panel to wake it.')) : null,
            server.order_waiting ? el('p', { class: 'line' }, 'Order #' + server.order_waiting + ' for this server is waiting. See "Orders" below.') : null,
            renewRow(state.data, server.identifier, '/servers/' + server.identifier + '/renew', function (result) { state.good = ordered(result); }),
            manageBox(server.identifier),
            server.upgrades.length ? el('div', { class: 'more' },
                el('span', null, 'Need more?'),
                el('select', { 'aria-label': 'Bigger plan for ' + server.name, disabled: state.busy, onchange: function (e) { state.upgrades[server.identifier] = e.target.value; } },
                    server.upgrades.map(function (u) { return el('option', { value: String(u.id), selected: String(u.id) === chosen }, u.name + ' - ' + u.memory + ' - ' + u.price + ' a month'); })),
                button('Upgrade', '', function () {
                    var plan = Number(state.upgrades[server.identifier] || chosen);
                    run(function () { return call('POST', '/servers/' + server.identifier + '/upgrade', { plan: plan }); }, function (result) { state.good = ordered(result); });
                }, !chosen)) : null);
    }

    // A VPS: a machine of its own. Address, login name and password once the owner has set it up.
    function vpsCard(v) {
        var tone = v.state === 'ended' ? 'bad' : v.state === 'due' ? 'due' : '';
        var open = !!state.shown[v.id];
        return el('div', { class: 'panel srv ' + tone },
            el('div', { class: 'row' },
                el('div', { class: 'who' },
                    el('b', null, v.name),
                    el('span', null, 'VPS, ' + v.plan + ' plan, ' + (v.free ? 'free' : v.price + ' a month') + (v.os ? ', ' + v.os : ''))),
                v.state === 'ended' ? el('span', { class: 'tag bad' }, 'Ended') : v.state === 'setup' ? el('span', { class: 'tag' }, 'Being set up') : null,
                el('span', { class: 'sp' }),
                v.can_renew ? button(v.free ? 'Renew (free)' : 'Renew (' + v.price + ')', 'main', function () {
                    if (!v.free && hasDeals(state.data)) {
                        if (state.renewing['vps' + v.id]) delete state.renewing['vps' + v.id]; else state.renewing['vps' + v.id] = { months: 1, code: '' };
                        draw();
                        return;
                    }
                    run(function () { return call('POST', '/vps/' + v.id + '/renew'); }, function (result) { state.good = ordered(result); });
                }) : null),
            v.line ? el('p', { class: 'line ' + tone }, v.line) : null,
            renewRow(state.data, 'vps' + v.id, '/vps/' + v.id + '/renew', function (result) { state.good = ordered(result); }),
            v.order_waiting ? el('p', { class: 'line' }, 'Order #' + v.order_waiting + ' for this VPS is waiting. See "Orders" below.') : null,
            v.address ? el('dl', { class: 'creds' },
                el('dt', null, 'Address'), el('dd', null, el('span', { class: 'pick' }, v.address)),
                el('dt', null, 'Login name'), el('dd', null, el('span', { class: 'pick' }, v.login)),
                el('dt', null, 'Password'), el('dd', null,
                    el('span', { class: 'pick' }, open ? (v.password || 'not set: ask us on Discord') : '********'),
                    el('button', { type: 'button', class: 'btn', onclick: function () { state.shown[v.id] = !open; draw(); } }, open ? 'Hide' : 'Show')),
                el('dt', null, 'Connect'), el('dd', null, el('span', { class: 'pick' }, 'ssh ' + v.login + '@' + v.address))) : null,
            v.info ? el('p', { class: 'line' }, 'Note from us: ' + v.info) : null);
    }

    var STATUS = { pending: 'waiting for payment', done: 'approved', rejected: 'rejected', cancelled: 'cancelled' };
    var KIND = { 'new': 'New server', renew: 'Renewal', upgrade: 'Upgrade' };

    // ---- paying online (version 2.0): Razorpay's own window for UPI / card, NOWPayments' page for crypto.
    // The panel checks every payment with Razorpay or NOWPayments itself; nothing here decides it was paid.
    var razorpayScript = null;
    function loadRazorpay() {
        if (window.Razorpay) return Promise.resolve();
        if (!razorpayScript) {
            razorpayScript = new Promise(function (resolve, reject) {
                var s = document.createElement('script');
                s.src = 'https://checkout.razorpay.com/v1/checkout.js';
                s.onload = function () { resolve(); };
                s.onerror = function () { razorpayScript = null; reject(new Error('The payment window could not be loaded. Check your connection and try again.')); };
                document.head.appendChild(s);
            });
        }
        return razorpayScript;
    }
    function settled(result) {
        if (!result) return;
        state.good = result.done === 'done' ? 'Paid. Thank you! Your order is done and the receipt is in your mail.'
            : result.done === 'paid' ? 'Paid. Thank you! We finish this one by hand and mail you when it is ready.'
            : 'We got the payment and are confirming it with the bank. This page shows it within a few minutes.';
    }
    function payRazorpay(order) {
        if (state.busy) return;
        state.busy = true; state.error = ''; state.good = null;
        draw();
        Promise.all([call('POST', '/orders/' + order.id + '/razorpay'), loadRazorpay()]).then(function (got) {
            var o = got[0];
            return new Promise(function (resolve, reject) {
                var win = new window.Razorpay({
                    key: o.key, order_id: o.order_id, amount: o.amount, currency: o.currency,
                    name: o.name, description: o.description, prefill: o.prefill, theme: { color: '#5fbf4a' },
                    handler: function (answer) {
                        call('POST', '/orders/' + order.id + '/razorpay/done', {
                            razorpay_order_id: answer.razorpay_order_id, razorpay_payment_id: answer.razorpay_payment_id, razorpay_signature: answer.razorpay_signature,
                        }).then(resolve, reject);
                    },
                    modal: { ondismiss: function () { resolve(null); } },
                });
                win.open();
            });
        }).then(function (result) {
            settled(result);
            return load();
        }).catch(function (e) {
            if (e.login) state.guest = true; else state.error = e.message;
        }).then(function () {
            state.busy = false;
            draw();
            if (state.good || state.error) window.scrollTo({ top: 0, behavior: 'smooth' });
        });
    }
    function payCrypto(order) {
        if (state.busy) return;
        state.busy = true; state.error = ''; state.good = null;
        draw();
        call('POST', '/orders/' + order.id + '/crypto').then(function (result) {
            window.location.href = result.url;
        }).catch(function (e) {
            if (e.login) state.guest = true; else state.error = e.message;
            state.busy = false;
            draw();
            window.scrollTo({ top: 0, behavior: 'smooth' });
        });
    }

    function payBox(order, discord) {
        var pay = order.pay;
        var online = pay.online || {};
        var other = !!(pay.qr || pay.upi_id || (pay.methods || []).length);
        return el('div', { class: 'paybox' },
            pay.qr ? el('div', { class: 'code' },
                el('img', { src: pay.qr, alt: 'UPI code for ' + pay.amount, width: 168, height: 168 }),
                el('span', null, 'Scan with any UPI app')) : null,
            el('div', { class: 'how' },
                el('h3', null, 'Pay ' + pay.amount),
                online.razorpay || online.crypto ? el('div', { class: 'online', style: 'display:flex;flex-wrap:wrap;gap:8px;margin:6px 0 4px' },
                    online.razorpay ? button('Pay now: UPI, card, netbanking', 'main', function () { payRazorpay(order); }) : null,
                    online.crypto ? button('Pay with crypto', online.razorpay ? 'gold' : 'main', function () { payCrypto(order); }) : null) : null,
                online.razorpay || online.crypto ? el('p', { class: 'line' }, 'Your server is switched on by itself as soon as the payment goes through.' + (other ? ' Or pay another way below.' : '')) : null,
                pay.upi_id ? el('p', null, 'UPI ID: ', el('b', { class: 'copy' }, pay.upi_id), ' - note: ', el('b', null, 'Order ' + order.id), ' - ', el('a', { href: pay.upi_link }, 'Open my UPI app')) : null,
                (pay.methods || []).map(function (m) {
                    return el('div', { class: 'way' },
                        m.qr ? el('img', { src: m.qr, alt: 'Code for ' + m.name, width: 96, height: 96 }) : null,
                        el('div', null,
                            el('b', null, m.name),
                            m.link ? el('div', null, el('a', { class: 'btn gold', href: m.link, target: '_blank', rel: 'noopener noreferrer' }, 'Pay ' + pay.amount + ' with ' + m.name))
                                : m.details ? el('div', { class: 'copy' }, m.details) : null));
                }),
                pay.text ? el('p', { class: 'pre' }, pay.text) : null,
                discord ? el('p', null, el('a', { href: discord, target: '_blank', rel: 'noopener noreferrer' }, 'Open Discord')) : null,
                order.pay_ref
                    ? el('p', { class: 'sent' }, 'Payment number sent: ' + order.pay_ref + '. We check it and switch your server on. You get a receipt by mail.')
                    : (online.razorpay || online.crypto) && !other ? null
                    : el('div', { class: 'paid' },
                        el('input', { type: 'text', maxlength: 110, placeholder: 'Payment number or transaction ID, after paying', 'aria-label': 'Payment number for order ' + order.id,
                            value: state.refs[order.id] || '', disabled: state.busy, oninput: function (e) { state.refs[order.id] = e.target.value; } }),
                        button('I have paid', 'main', function () {
                            var ref = (state.refs[order.id] || '').trim();
                            if (ref.length < 6) { state.error = 'Type the payment number or transaction ID first (at least 6 letters or digits).'; state.good = null; draw(); return; }
                            run(function () { return call('POST', '/orders/' + order.id + '/paid', { ref: ref }); }, function () { state.good = 'Thanks. We got the payment number and will check it.'; });
                        }))));
    }

    function orderCard(order, discord) {
        return el('div', { class: 'panel ord' },
            el('div', { class: 'row' },
                el('div', { class: 'who' },
                    el('b', null, order.free
                        ? 'Request #' + order.id + ': free VPS, ' + order.plan
                        : 'Order #' + order.id + ': ' + (order.vps ? (order.type === 'renew' ? 'VPS renewal' : 'New VPS') : KIND[order.type] || 'Order') + ', ' + order.plan + ' (' + order.price
                        + (order.months > 1 ? ' for ' + order.months + ' months' : '') + (order.coupon ? ', code ' + order.coupon : '') + ')'),
                    el('span', null, '"' + order.name + '" - ' + (order.free && order.status === 'pending' ? 'waiting for our answer' : order.free && order.status === 'done' ? 'accepted' : order.free && order.status === 'rejected' ? 'not accepted' : STATUS[order.status] || order.status) + ', ' + order.placed)),
                el('span', { class: 'sp' }),
                order.status === 'pending' ? button(order.free ? 'Cancel request' : 'Cancel order', 'red', function () { run(function () { return call('POST', '/orders/' + order.id + '/cancel'); }); }) : null),
            order.note ? el('p', { class: 'line' }, 'Note from us: ' + order.note) : null,
            order.status === 'pending' && order.pay ? payBox(order, discord) : null);
    }

    // ---- "pick your size" plans: sliders for memory, storage and CPU, the price worked out as they move
    function gb(mb) { var g = mb / 1024; return (g % 1 === 0 ? String(g) : g.toFixed(1)) + ' GB'; }
    function coresText(cpu) { var n = Math.max(0.5, Math.round(cpu / 10) / 10); return n + (n === 1 ? ' core' : ' cores'); }
    // The CPU a server really gets is the picked number times c.boost, at most c.cpu_top (the pages show that).
    function shownCpu(c, cpu) { return Math.min(c.cpu_top || 100000, Math.round(cpu * (c.boost || 1))); }
    function cpuText(c, cpu) { return c.cores ? coresText(cpu) : shownCpu(c, cpu) + '%'; }
    function specOf(plan) {
        var c = plan.custom;
        var s = state.specs[plan.id];
        if (!s) s = state.specs[plan.id] = { memory: c.min[0], disk: c.min[1], cpu: c.min[2] };
        return s;
    }
    function customPrice(plan) {
        var c = plan.custom, s = specOf(plan), r = c.rate;
        var v = (r.base || 0) + s.memory / 1024 * (r.memory || 0) + s.disk / 1024 * (r.disk || 0) + Math.max(0, s.cpu - 100) / 100 * (r.cpu || 0);
        v = Math.max(v, r.min || 0);
        v = c.whole ? Math.round(v) : Math.round(v * 100) / 100;
        return c.symbol + (c.whole ? v.toLocaleString('en-IN') : v.toFixed(2));
    }
    function priceText(plan) { return plan.custom ? customPrice(plan) : plan.price; }
    // moving a slider changes only these texts (drawing the page again would stop the drag)
    function paintSpec(plan) {
        var s = specOf(plan), c = plan.custom;
        var put = function (id, text) { var n = document.getElementById(id); if (n) n.textContent = text; };
        put('spec-memory', gb(s.memory)); put('spec-disk', gb(s.disk)); put('spec-cpu', cpuText(c, s.cpu));
        put('spec-price', customPrice(plan));
        put('order-btn', 'Place order (' + customPrice(plan) + ' a month)');
    }
    function sizeBox(plan, deals) {
        var c = plan.custom, s = specOf(plan);
        var slider = function (label, key, i, text) {
            return el('label', { class: 'slide' },
                el('span', null, label, ': ', el('b', { id: 'spec-' + key }, text)),
                el('input', { type: 'range', min: String(c.min[i]), max: String(c.max[i]), step: String(c.step[i]), value: String(s[key]), disabled: state.busy,
                    'aria-label': label,
                    oninput: function (e) { s[key] = Number(e.target.value); paintSpec(plan); },
                    onchange: function () { if (deals) askQuote(plan); } }));
        };
        return el('div', { class: 'sizes' },
            el('h4', null, 'Pick your size'),
            slider('Memory', 'memory', 0, gb(s.memory)),
            slider('Storage', 'disk', 1, gb(s.disk)),
            slider(c.cores ? 'Cores' : 'CPU', 'cpu', 2, cpuText(c, s.cpu)),
            el('p', { class: 'explain' }, 'Price for this size: ', el('b', { id: 'spec-price' }, customPrice(plan)), ' a month'));
    }

    function planCard(plan, block, chosen, needs) {
        // no stock line while a plan can be had; only "Sold out" (or why not) when it cannot
        var tag = plan.out || plan.label === 'Orders closed' || plan.label === 'Busy right now' ? el('span', { class: 'stock out' }, plan.label) : null;
        var pick = function () { state.planId = plan.id; draw(); var form = document.getElementById('new-form'); if (form) form.scrollIntoView({ behavior: 'smooth', block: 'center' }); };
        return el('div', { class: 'plan panel' + (chosen ? ' sel' : '') + (plan.featured ? ' pick' : '') },
            plan.featured ? el('span', { class: 'ribbon' }, 'Recommended') : null,
            el('div', { class: 'band', style: 'background:' + BAND[block] }),
            el('div', { class: 'in' },
                el('div', { class: 'who' }, icon(block), el('b', null, plan.name)),
                plan.blurb ? el('p', { class: 'blurb' }, plan.blurb) : null,
                el('div', null, el('span', { class: 'price' }, plan.price, plan.free ? null : el('small', null, ' /mo'))),
                el('ul', null,
                    el('li', null, el('span', null, 'Memory'), el('b', null, plan.custom ? gb(plan.custom.min[0]) + ' – ' + gb(plan.custom.max[0]) : plan.memory)),
                    el('li', null, el('span', null, 'CPU'), el('b', null, plan.custom
                        ? (plan.custom.cores ? coresText(plan.custom.min[2]).replace(/ cores?$/, '') + ' – ' + coresText(plan.custom.max[2]) : shownCpu(plan.custom, plan.custom.min[2]) + '% – ' + shownCpu(plan.custom, plan.custom.max[2]) + '%')
                        : plan.kind === 'vps' ? plan.cores : Math.round(Number(plan.cpu) || 0) + '%')),
                    el('li', null, el('span', null, 'Storage'), el('b', null, plan.custom ? gb(plan.custom.min[1]) + ' – ' + gb(plan.custom.max[1]) : plan.disk)),
                    plan.kind === 'vps' ? el('li', null, el('span', null, 'Root access'), el('b', null, 'Yes')) : [
                        el('li', null, el('span', null, 'Backups'), el('b', null, String(plan.backups))),
                        el('li', null, el('span', null, 'Databases'), el('b', null, String(plan.databases)))]),
                tag,
                plan.sleeps ? el('p', { class: 'blurb' }, 'Sleeps while nobody is online. Wakes when you join.') : null,
                !plan.available && plan.why ? el('p', { class: 'blurb' }, plan.why) : null,
                el('div', { class: 'act' },
                    plan.available && plan.free && needs.length
                        ? button('Connect ' + needs.map(function (n) { return n.name; }).join(' + ') + ' first', '', function () {
                            var box = document.getElementById('connect');
                            if (box) box.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        })
                        : plan.available
                        ? button(chosen ? 'Chosen' : plan.free ? 'Choose (free)' : plan.custom ? 'Pick your size' : 'Choose', chosen ? 'gold' : 'main', pick)
                        : plan.out
                        ? button(plan.waiting ? 'We will mail you (press to stop)' : 'Tell me when it is back', plan.waiting ? '' : 'main', function () { askWait(plan); })
                        : el('span', { class: 'btn off' }, plan.label))));
    }

    // "Tell me when it is back" (press again to stop)
    function askWait(plan) {
        run(function () { return call('POST', '/plans/' + plan.id + '/wait'); }, function (result) {
            state.good = result.waiting ? 'Done. You get a mail as soon as ' + plan.name + ' is back.' : 'Okay, no mail for ' + plan.name + '.';
        });
    }

    function newServer(data) {
        var kind = state.kind;
        var seen = 0;
        var vps = kind === 'vps';
        var plans = data.plans.filter(function (p) { return kindOf(p) === kind; });
        var blocked = (data.needs || []).length > 0;
        var plan = data.plans.filter(function (p) { return p.id === state.planId && p.available && !(p.free && blocked); })[0] || null;
        var types = vps ? ((plan && plan.free && data.vps_free_os) || data.vps_os || []).map(function (name) { return { id: name, name: name }; }) : (data.types && data.types[kind]) || [];
        var picked = vps ? state.os : state.type;
        var type = types.some(function (t) { return String(t.id) === String(picked); }) ? String(picked) : types.length ? String(types[0].id) : '';
        var kinds = [['minecraft', 'Minecraft servers'], ['bot', 'Discord bots and apps'], ['vps', 'VPS']].filter(function (k) {
            return data.plans.some(function (p) { return kindOf(p) === k[0]; });
        });
        var tab = function (value, label) {
            return el('button', { type: 'button', class: 'btn' + (kind === value ? ' main' : ''), 'aria-pressed': kind === value ? 'true' : 'false', onclick: function () { state.kind = value; state.planId = null; state.type = ''; draw(); } }, label);
        };
        var needs = vps || !plan ? [] : ((types.filter(function (x) { return String(x.id) === type; })[0] || {}).setup || []);
        var submit = function () {
            var name = state.name.trim();
            if (!plan) { state.error = 'Pick a plan first.'; state.good = null; draw(); return; }
            if (name.length < 3) { state.error = 'Give it a name of at least 3 letters.'; state.good = null; draw(); return; }
            if (vps && plan.free && state.note.trim().length < 10) { state.error = 'Tell us in a sentence what you will use the VPS for.'; state.good = null; draw(); return; }
            var body = vps ? { plan: plan.id, name: name, os: type, note: state.note } : { plan: plan.id, name: name, type: Number(type), note: state.note };
            if (!plan.free) { body.months = state.months || 1; body.code = state.code || ''; }
            specBody(plan, body);
            run(function () {
                return call('POST', '', body).catch(function (e) {
                    if (!/sold out/i.test(e.message || '')) throw e;
                    return { soldOut: true };      // it sold out while the form was being filled in
                });
            }, function (result) {
                if (result.soldOut) {
                    var gone = plan;
                    state.planId = null;
                    state.next = function () {
                        if (gone.waiting) { state.good = gone.name + ' just sold out. You are already on the list: we mail you as soon as it is back.'; draw(); window.scrollTo({ top: 0, behavior: 'smooth' }); return; }
                        if (window.confirm(gone.name + ' just sold out, sorry. Want a mail as soon as it is back?')) askWait(gone);
                        else { state.error = gone.name + ' just sold out. Pick another plan, or come back later.'; draw(); window.scrollTo({ top: 0, behavior: 'smooth' }); }
                    };
                    return;
                }
                state.good = result.created
                    ? el('span', null, 'Your server "' + result.name + '" is being set up. This takes a minute or two. ', el('a', { href: '/server/' + result.identifier, target: '_blank', rel: 'noopener' }, 'Open it in the panel'))
                    : ordered(result);
                state.name = ''; state.note = ''; state.planId = null;
                state.months = 1; state.code = ''; state.quote = null; state.quoteFor = ''; state.quoteBad = '';
            });
        };
        var deals = !!plan && !plan.free && hasDeals(data);
        return [
            el('h2', null, 'Get a new server'),
            kinds.length > 1 ? el('div', { class: 'tabs' }, kinds.map(function (k) { return tab(k[0], k[1]); })) : null,
            el('h3', { class: 'stepname' }, '1. Pick a plan'),
            plans.length
                ? el('div', { class: 'plans' }, plans.map(function (p) {
                    var block = p.free ? 'grass' : ORES[kind][seen++ % 6];
                    return planCard(p, block, !!plan && plan.id === p.id, data.needs || []);
                }))
                : el('p', { class: 'fine' }, 'There are no plans here yet.'),
            el('h3', { class: 'stepname' }, vps ? '2. Name it and choose the system' : '2. Name it and choose the type'),
            el('div', { class: 'panel form' + (plan ? '' : ' idle'), id: 'new-form' },
                el('div', { class: 'fields' },
                    el('label', null, el('span', null, vps ? 'A name for it' : 'Server name'),
                        el('input', { type: 'text', maxlength: 40, placeholder: vps ? 'My VPS' : 'My server', value: state.name, disabled: !plan || state.busy, oninput: function (e) { state.name = e.target.value; } })),
                    el('label', null, el('span', null, vps ? 'System' : kind === 'bot' ? 'What it runs on' : 'Server type'),
                        el('select', { disabled: !plan || state.busy, onchange: function (e) { if (vps) state.os = e.target.value; else state.type = e.target.value; } },
                            types.map(function (t) { return el('option', { value: String(t.id), selected: String(t.id) === type }, t.name); }))),
                    plan && !plan.free ? el('label', null, el('span', null, 'Note for us (optional)'),
                        el('input', { type: 'text', maxlength: 300, placeholder: 'Your Discord name, for example', value: state.note, disabled: state.busy, oninput: function (e) { state.note = e.target.value; } })) : null,
                    plan && plan.free && vps ? el('label', { class: 'wide' }, el('span', null, 'What will you use it for? (we read every request)'),
                        el('input', { type: 'text', maxlength: 300, placeholder: 'For example: learning Linux, hosting my bot and a small website', value: state.note, disabled: state.busy, oninput: function (e) { state.note = e.target.value; } })) : null),
                el('p', { class: 'explain' }, !plan
                    ? 'Pick a plan above first.'
                    : vps && plan.free
                        ? (data.vps_auto ? 'Free VPS: your machine is made right away, which takes a few minutes, and we mail you the login.' : 'Free VPS: this sends a request. We read it by hand, usually within a day, and mail you either way. If it is accepted we make the machine and mail you the login.') + ' It is free for ' + data.free_days + ' days at a time: press Renew on this page to keep it. Not renewed: it is switched off, and ' + data.delete_days + ' days later it goes to someone else.'
                    : vps
                        ? 'VPS: this places an order for ' + data.paid_days + ' days. You then see how to pay. After the payment we set the machine up by hand and mail you when it is ready: that can take up to a day. Its days start when it is ready. The address, login name and password then show on this page.'
                    : plan.free
                        ? 'Free: your server is created right away. Press Renew on this page once every ' + data.free_days + ' days to keep it. Not renewed: it is suspended, and deleted ' + data.delete_days + ' days later. We mail you before that.'
                        : 'Paid plan: this places an order for ' + data.paid_days * (deals ? state.months || 1 : 1) + ' days. You then see how to pay. As soon as the payment goes through, the server is made and you get a receipt by mail. A paid server is never deleted for not renewing, only suspended.'),
                plan && plan.custom ? sizeBox(plan, deals) : null,
                needs.length ? el('p', { class: 'explain' }, 'This type needs your own details before it can start: ' + needs.join(', ') + '. After the server is made, open it in the panel, go to Startup, fill them in, then press Start.') : null,
                deals ? dealRow(data, state, function () { askQuote(plan); }) : null,
                deals ? el('p', { class: 'quote', id: 'quote-line' }) : null,
                el('div', { class: 'row' },
                    el('a', { class: 'rules', href: '/rules', target: '_blank', rel: 'noopener' }, 'Rules and refunds'),
                    el('span', { class: 'sp' }),
                    (function () {
                        var b = button(state.busy ? 'Working...' : plan && plan.free && vps ? 'Send my request' : plan && !plan.free ? (deals && (state.months || 1) > 1 ? 'Place order (' + state.months + ' months)' : 'Place order (' + priceText(plan) + ' a month)') : 'Create server', 'main big', submit, !plan || !type);
                        if (plan && plan.custom && !(deals && (state.months || 1) > 1) && !state.busy) b.id = 'order-btn';
                        return b;
                    })())),
        ];
    }

    // ---- put it on the page
    function draw() {
        mine.textContent = '';
        shop.textContent = '';
        if (state.guest) {
            shopLayer.hidden = true;
            add(mine, el('p', { class: 'fine' }, 'Taking you to the log in page...'));
            toLogin();
            return;
        }
        if (!state.data) {
            shopLayer.hidden = true;
            add(mine, state.error ? el('div', { class: 'panel msg bad', role: 'alert' }, state.error) : el('p', { class: 'fine' }, 'Loading...'));
            return;
        }
        var data = state.data;
        var servers = data.servers || [];
        var machines = data.vps || [];
        var orders = (data.orders || []).filter(function (o) { return o.status !== 'done'; }).slice(0, 5);
        whoBar(data);
        add(mine, notes());
        if ((data.needs || []).length) add(mine, connectBox(data.needs));
        if ((data.offers || []).length) {
            add(mine, el('h2', null, 'Offered to you'));
            add(mine, data.offers.map(function (o) {
                return el('div', { class: 'panel srv' },
                    el('div', { class: 'row' },
                        el('div', { class: 'who' }, el('b', null, o.name),
                            el('span', null, 'From ' + o.from + ', ' + o.plan + ' plan' + (o.free ? ', free' : ', ' + o.price + ' a month') + (o.until ? ', good until ' + o.until : '') + '. Answer by ' + o.ends + '.')),
                        el('span', { class: 'sp' }),
                        button('Accept', 'main', function () {
                            run(function () { return call('POST', '/gifts/' + o.id + '/accept'); }, function () { state.good = '"' + o.name + '" is yours now. You renew it from now on.'; });
                        }),
                        button('Decline', 'red', function () {
                            run(function () { return call('POST', '/gifts/' + o.id + '/decline'); }, function () { state.good = 'Declined. ' + o.from + ' keeps it.'; });
                        })));
            }));
        }
        add(mine, el('h2', null, 'Your servers'));
        var others = data.others || [];
        add(mine, servers.length
            ? servers.map(serverCard)
            : machines.length || others.length || (data.shared || []).length ? null : el('p', { class: 'fine' }, 'You have no server on a plan yet. Pick one below.'));
        add(mine, machines.map(vpsCard));
        if (others.length) {
            // servers made for you by hand in the panel: nothing to renew
            add(mine, el('h2', { class: 'again' }, 'Your other servers'));
            add(mine, others.map(function (s) {
                return el('div', { class: 'panel srv' },
                    el('div', { class: 'row' },
                        el('div', { class: 'who' }, el('b', null, s.name), el('span', null, 'Not on a plan: never needs renewing' + (s.shares ? '. Shared with ' + s.shares + (s.shares === 1 ? ' person' : ' people') : ''))),
                        s.suspended ? el('span', { class: 'tag bad' }, 'Suspended') : null,
                        el('span', { class: 'sp' }),
                        manageButton(s.identifier),
                        el('a', { class: 'btn', href: '/server/' + s.identifier, target: '_blank', rel: 'noopener' }, 'Open in the panel')),
                    manageBox(s.identifier));
            }));
        }
        if (orders.length) {
            add(mine, el('h2', { class: 'again' }, 'Orders'));
            add(mine, orders.map(function (o) { return orderCard(o, data.discord_url); }));
        }
        if ((data.shared || []).length) {
            add(mine, el('h2', { class: 'again' }, 'Shared with you'));
            add(mine, data.shared.map(sharedCard));
        }
        if (data.invite) add(mine, inviteBox(data.invite));
        if (data.tickets_on) add(mine, helpBox(data));
        shopLayer.hidden = false;
        add(shop, newServer(data));
        // the amount for the picked period and code (kept when the page is drawn again)
        var chosen = data.plans.filter(function (p) { return p.id === state.planId && p.available && !p.free; })[0];
        if (chosen && hasDeals(data)) { askQuote(chosen); paintQuote(); }
    }

    function first() {
        load().then(function (fresh) {
            if (fresh) {
                if (new URLSearchParams(window.location.search).get('paid')) {
                    // back from NOWPayments' page
                    state.good = 'Thanks. A crypto payment counts once the network has confirmed it, usually within a few minutes up to an hour. Your order then finishes by itself and you get a receipt by mail.';
                    window.history.replaceState(null, '', '/my-servers');
                }
                var welcome = new URLSearchParams(window.location.search).get('welcome');
                if (welcome === 'discord' || welcome === 'google') {
                    // the account was just made with Discord or Google (the discord-join add-on sends people here)
                    var made = welcome === 'discord' ? 'Discord' : 'Google';
                    var todo = (fresh.needs || []).map(function (n) { return n.name; });
                    state.good = 'Welcome! Your account is ready and ' + made + ' is connected. From now on, log in with "Log in with ' + made + '".'
                        + (todo.length ? ' For a free server, also connect ' + todo.join(' and ') + ' below.' : ' You can pick a plan below.');
                    window.history.replaceState(null, '', '/my-servers');
                }
                if (new URLSearchParams(window.location.search).get('linked')) {
                    // back from connecting Discord or Google
                    var still = (fresh.needs || []).map(function (n) { return n.name; });
                    if (still.length) state.error = 'Still to connect: ' + still.join(' and ') + '. If you just tried one of them and it is still listed, that account is already connected to another member here.';
                    else state.good = 'Connected. You can pick a free plan now.';
                    window.history.replaceState(null, '', '/my-servers');
                }
                var storeBack = new URLSearchParams(window.location.search).get('store');
                if (storeBack) {
                    // back from Google after "Connect Google Drive"
                    var said = {
                        drive: 'Google Drive is connected. Backups of that server now go to the folder "Orion backups" in your Drive.',
                        cancelled: 'Google Drive was not connected (you cancelled it at Google).',
                        noscope: 'Google Drive was not connected: tick the box that lets Orion add files to your Drive, then try again.',
                        login: 'Log in here first, then press Connect Google Drive again.',
                        expired: 'That took too long. Press Connect Google Drive again.',
                    };
                    if (storeBack === 'drive') state.good = said.drive;
                    else state.error = said[storeBack] || 'Google Drive could not be connected. Try again, or use a bucket.';
                    window.history.replaceState(null, '', '/my-servers');
                }
                var wanted = Number(new URLSearchParams(window.location.search).get('plan'));
                var plan = fresh.plans.filter(function (p) { return p.id === wanted; })[0];
                if (plan) {
                    state.kind = kindOf(plan);
                    if (plan.available) state.planId = plan.id;
                } else if (fresh.plans.length && !fresh.plans.some(function (p) { return kindOf(p) === 'minecraft'; })) {
                    state.kind = kindOf(fresh.plans[0]);
                }
            }
            draw();
            if (fresh && window.location.hash === '#help') {
                var help = document.getElementById('help');
                if (help) help.scrollIntoView({ block: 'start' });
            }
            if (fresh && state.planId) {
                var form = document.getElementById('new-form');
                if (form) form.scrollIntoView({ block: 'center' });
            }
        });
    }

    draw();
    first();
})();
