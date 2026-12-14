// Orion Hosting 2.7: the "Website domain" page inside a server (OrionHostingProxy.php).
// Written by hand as plain JavaScript (no build step), like the Subdomain page. It uses the panel's
// own React, boxes and buttons, so it follows the panel's theme; if the panel renames one of those
// parts the page falls back to a plain version instead of going blank.

const React = window.React;
if (!React) throw new Error('window.React is not available for extension module rendering.');

const h = React.createElement;
const { useState, useEffect, useCallback } = React;
const MODULES = window.__REVIACTYL_MODULES || {};
const part = (key, name) => {
    const mod = MODULES[key];
    if (!mod) return null;
    return name ? mod[name] || null : mod.default || null;
};

const PageBlock = part('reviactyl/elements/ServerContentBlock');
const GreyBox = part('reviactyl/elements/TitledGreyBox');
const PanelButton = part('reviactyl/components/button/index', 'Button');
const PanelSpinner = part('reviactyl/elements/Spinner');

const API = '/api/client/extensions/orion-hosting/servers/';

const serverId = () => {
    const match = window.location.pathname.match(/\/server\/([^/]+)/);
    return match ? match[1] : '';
};

const xsrf = () => {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
};

const call = async (method, body) => {
    const response = await fetch(API + serverId() + '/proxy', {
        method,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': xsrf(),
        },
        body: body ? JSON.stringify(body) : undefined,
    });
    let data = null;
    try {
        data = await response.json();
    } catch (error) {
        data = null;
    }
    if (!response.ok) {
        const detail = data && data.errors && data.errors[0] && data.errors[0].detail;
        throw new Error(detail || (data && data.message) || 'The panel answered with an error (' + response.status + ').');
    }
    return data;
};

const Box = ({ title, children }) =>
    GreyBox
        ? h(GreyBox, { title }, children)
        : h(
              'div',
              { className: 'rounded-ui border border-gray-700 bg-gray-800' },
              h('div', { className: 'p-3 text-sm font-semibold' }, title),
              h('div', { className: 'p-3' }, children),
          );

const ActionButton = ({ danger, ...props }) => {
    if (PanelButton) return h(danger ? PanelButton.Danger || PanelButton : PanelButton, props);
    return h('button', { ...props, className: 'rounded-ui border border-gray-500 px-4 py-2 text-sm' });
};

const Note = ({ tone, children }) =>
    h(
        'div',
        {
            role: tone === 'error' ? 'alert' : 'status',
            className:
                'rounded-ui border px-4 py-3 text-sm ' +
                (tone === 'error'
                    ? 'border-red-500/30 bg-red-500/20 text-gray-50'
                    : tone === 'good'
                      ? 'border-green-500/30 bg-green-500/20 text-gray-50'
                      : 'border-yellow-500/30 bg-yellow-500/20 text-gray-50'),
        },
        children,
    );

const Copy = ({ value }) => {
    const [copied, setCopied] = useState(false);
    const copy = () => {
        if (!navigator.clipboard) return;
        navigator.clipboard.writeText(value).then(() => {
            setCopied(true);
            window.setTimeout(() => setCopied(false), 1500);
        });
    };
    return h(
        'span',
        { className: 'inline-flex flex-wrap items-center gap-3' },
        h('code', { className: 'rounded-ui bg-gray-900 px-3 py-2 text-sm text-gray-50' }, value),
        h('button', { type: 'button', className: 'text-xs text-gray-300 underline', onClick: copy }, copied ? 'Copied' : 'Copy'),
    );
};

const Field = ({ label, value }) =>
    h('div', { className: 'mb-3 flex flex-wrap items-center gap-3' }, h('span', { className: 'w-32 text-sm text-gray-300' }, label), h(Copy, { value: String(value) }));

const WHAT = { live: 'Working', setting: 'Getting the HTTPS certificate', failed: 'Not working yet', dns: 'Waiting for the domain to point here' };
const COLOUR = { live: 'text-green-400', setting: 'text-yellow-400', failed: 'text-red-400', dns: 'text-yellow-400' };

// What to add where the member manages the domain.
const Records = ({ entry }) =>
    h(
        'div',
        { className: 'mt-3 rounded-ui border border-gray-700 p-3 text-sm' },
        h('p', { className: 'mb-3' }, 'Add one entry where you manage ' + entry.domain + ':'),
        entry.domain.split('.').length > 2
            ? h('div', null, h(Field, { label: 'Type', value: 'CNAME' }), h(Field, { label: 'Name', value: entry.domain.split('.')[0] }), h(Field, { label: 'Points to', value: entry.target }))
            : h('div', null, h(Field, { label: 'Type', value: 'A' }), h(Field, { label: 'Name', value: '@' }), h(Field, { label: 'Points to', value: entry.ip })),
        h(
            'p',
            { className: 'mt-1 text-xs text-gray-300' },
            'For a name like app.example.com, CNAME to ' + entry.target + '. For the bare example.com, an A entry to ' + entry.ip + '. On Cloudflare keep the cloud grey (DNS only). New entries can take a few minutes to show; we also check by ourselves every 15 minutes.',
        ),
    );

const Entry = ({ entry, busy, act }) => {
    const [asking, setAsking] = useState(false);
    return h(
        'div',
        { className: 'mb-4 rounded-ui border border-gray-700 p-3' },
        h(
            'div',
            { className: 'flex flex-wrap items-center justify-between gap-3' },
            h(
                'div',
                null,
                entry.state === 'live'
                    ? h('a', { href: entry.url, target: '_blank', rel: 'noopener noreferrer', className: 'font-semibold text-gray-50 underline' }, entry.domain)
                    : h('span', { className: 'font-semibold text-gray-50' }, entry.domain),
                h('div', { className: 'mt-1 text-xs ' + (COLOUR[entry.state] || 'text-gray-300') }, (WHAT[entry.state] || entry.state) + ' · port ' + entry.port),
                entry.note ? h('div', { className: 'mt-1 text-xs text-gray-300' }, entry.note) : null,
            ),
            h(
                'div',
                { className: 'flex flex-wrap gap-2' },
                entry.state === 'dns' || entry.state === 'failed'
                    ? h(ActionButton, { type: 'button', disabled: busy, onClick: () => act({ action: 'check', id: entry.id }, 'Checked ' + entry.domain + '.') }, 'Check')
                    : null,
                asking
                    ? h(ActionButton, { type: 'button', danger: true, disabled: busy, onClick: () => act({ action: 'remove', id: entry.id }, entry.domain + ' is removed. It stops opening this server within a minute.') }, 'Yes, remove')
                    : h(ActionButton, { type: 'button', danger: true, disabled: busy, onClick: () => setAsking(true) }, 'Remove'),
            ),
        ),
        entry.state === 'dns' ? h(Records, { entry }) : null,
    );
};

const WebsiteDomain = () => {
    const [data, setData] = useState(null);
    const [failure, setFailure] = useState('');
    const [done, setDone] = useState('');
    const [domain, setDomain] = useState('');
    const [port, setPort] = useState('');
    const [busy, setBusy] = useState(false);
    // version 2.8: 'free' = a free address on one of our member domains, 'own' = a domain they own
    const [mode, setMode] = useState('free');
    const [name, setName] = useState('');
    const [base, setBase] = useState('');

    const take = useCallback((result) => {
        const p = result.proxy;
        setData(p);
        setPort((now) => (now && p.ports.indexOf(Number(now)) !== -1 ? now : String(p.ports[0] || '')));
        const free = p.free || [];
        setBase((now) => (now && free.indexOf(now) !== -1 ? now : free[0] || ''));
        if (!free.length) setMode('own');
    }, []);

    useEffect(() => {
        call('GET')
            .then(take)
            .catch((error) => setFailure(error.message));
    }, [take]);

    // While something is being set up, look again every 20 seconds.
    useEffect(() => {
        if (!data || !data.list.some((x) => x.state === 'setting')) return undefined;
        const timer = window.setInterval(() => call('GET').then(take).catch(() => undefined), 20000);
        return () => window.clearInterval(timer);
    }, [data, take]);

    const act = (body, message) => {
        setBusy(true);
        setFailure('');
        setDone('');
        return call('POST', body)
            .then((result) => {
                take(result);
                setDone(typeof message === 'function' ? message(result.proxy) : message);
                return true;
            })
            .catch((error) => {
                setFailure(error.message);
                return false;
            })
            .finally(() => setBusy(false));
    };

    const add = (event) => {
        event.preventDefault();
        if (mode === 'free') {
            const wanted = name.trim().toLowerCase();
            act({ action: 'free', name: wanted, base, port: Number(port) }, wanted + '.' + base + ' is yours. Getting the HTTPS certificate now (about a minute).').then((ok) => ok && setName(''));
            return;
        }
        const typed = domain.trim().toLowerCase();
        act({ action: 'add', domain: typed, port: Number(port) }, (p) => {
            const x = p.list.filter((y) => y.domain === typed)[0];
            return x && x.state !== 'dns' ? 'Added. Getting the HTTPS certificate now (about a minute).' : 'Added. Now add the entry shown below where you manage your domain.';
        }).then((ok) => ok && setDomain(''));
    };

    let body;
    if (!data) {
        body = failure ? h(Note, { tone: 'error' }, failure) : PanelSpinner ? h(PanelSpinner, { centered: true }) : h('p', null, 'Loading...');
    } else {
        const full = data.list.length >= data.max;
        body = h(
            'div',
            { className: 'flex flex-col gap-4' },
            failure ? h(Note, { tone: 'error' }, failure) : null,
            done ? h(Note, { tone: 'good' }, done) : null,
            h(
                Box,
                { title: 'Your website on your own domain' },
                h(
                    'p',
                    { className: 'mb-4 text-sm' },
                    'Open a website or bot dashboard running on this server at a domain you own, with HTTPS made for you. Your app has to listen on one of this server\'s ports, on 0.0.0.0 (not localhost).',
                ),
                data.list.length ? data.list.map((entry) => h(Entry, { key: entry.id, entry, busy, act })) : h('p', { className: 'text-sm text-gray-300' }, 'No domain yet.'),
            ),
            !data.on
                ? h(Note, null, data.why)
                : full
                  ? h(Note, null, data.max === 0 ? 'This server has no website domains.' : 'This server can have ' + data.max + ' domain' + (data.max === 1 ? '' : 's') + '. Remove one to add another.')
                  : !data.ports.length
                    ? h(Note, null, 'This server has no ports yet.')
                    : h(
                          Box,
                          { title: 'Add a domain' },
                          h(
                              'form',
                              { onSubmit: add },
                              (data.free || []).length
                                  ? h(
                                        'div',
                                        { className: 'mb-4 flex flex-wrap gap-4 text-sm text-gray-200', role: 'radiogroup' },
                                        [['free', 'Free address'], ['own', 'My own domain']].map(([value, label]) =>
                                            h(
                                                'label',
                                                { key: value, className: 'inline-flex items-center gap-2' },
                                                h('input', { type: 'radio', name: 'wd-mode', value, checked: mode === value, onChange: () => setMode(value) }),
                                                label,
                                            ),
                                        ),
                                    )
                                  : null,
                              h(
                                  'div',
                                  { className: 'flex flex-wrap items-end gap-3' },
                                  mode === 'free'
                                      ? h(
                                            'label',
                                            { className: 'flex flex-col gap-2 text-sm text-gray-200' },
                                            'Name',
                                            h(
                                                'span',
                                                { className: 'flex flex-wrap items-center gap-2' },
                                                h('input', {
                                                    type: 'text',
                                                    value: name,
                                                    maxLength: 24,
                                                    autoComplete: 'off',
                                                    spellCheck: false,
                                                    placeholder: 'mybot',
                                                    onChange: (event) => setName(event.target.value.toLowerCase().replace(/[^a-z0-9-]/g, '')),
                                                    className: 'w-40 max-w-full rounded-ui border border-gray-600 bg-gray-700 p-2 text-sm text-gray-50',
                                                }),
                                                h(
                                                    'select',
                                                    { 'aria-label': 'Domain', value: base, onChange: (event) => setBase(event.target.value), className: 'rounded-ui border border-gray-600 bg-gray-700 p-2 text-sm text-gray-50' },
                                                    (data.free || []).map((d) => h('option', { key: d, value: d }, '.' + d)),
                                                ),
                                            ),
                                        )
                                      : h(
                                            'label',
                                            { className: 'flex flex-col gap-2 text-sm text-gray-200' },
                                            'Domain',
                                            h('input', {
                                                type: 'text',
                                                value: domain,
                                                maxLength: 253,
                                                autoComplete: 'off',
                                                spellCheck: false,
                                                placeholder: 'app.example.com',
                                                onChange: (event) => setDomain(event.target.value.toLowerCase().replace(/[^a-z0-9.\-]/g, '')),
                                                className: 'w-72 max-w-full rounded-ui border border-gray-600 bg-gray-700 p-2 text-sm text-gray-50',
                                            }),
                                        ),
                                  h(
                                      'label',
                                      { className: 'flex flex-col gap-2 text-sm text-gray-200' },
                                      'Port on this server',
                                      h(
                                          'select',
                                          { value: port, onChange: (event) => setPort(event.target.value), className: 'rounded-ui border border-gray-600 bg-gray-700 p-2 text-sm text-gray-50' },
                                          data.ports.map((n) => h('option', { key: n, value: String(n) }, String(n))),
                                      ),
                                  ),
                              ),
                              h(
                                  'p',
                                  { className: 'mt-2 text-xs text-gray-300' },
                                  (mode === 'free'
                                      ? (name ? 'Your website opens at https://' + name + '.' + base + '. ' : '') + '3 to 24 small letters, digits and dashes. Nothing else to set up. '
                                      : 'A domain you own, like app.example.com or example.com. ') +
                                      data.list.length + ' of ' + data.max + ' used.',
                              ),
                              h(
                                  'div',
                                  { className: 'mt-6 flex justify-end' },
                                  h(ActionButton, { type: 'submit', disabled: busy || (mode === 'free' ? name.length < 3 || !base : domain.trim().length < 4) }, mode === 'free' ? 'Get this address' : 'Add domain'),
                              ),
                          ),
                      ),
        );
    }

    return PageBlock ? h(PageBlock, { title: 'Website domain' }, body) : h('div', { className: 'p-4' }, h('h1', { className: 'mb-4 text-4xl' }, 'Website domain'), body);
};

export default WebsiteDomain;
