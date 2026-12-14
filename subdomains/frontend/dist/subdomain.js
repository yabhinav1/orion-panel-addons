// Orion Subdomains: the "Subdomain" page inside a Minecraft server.
// Written by hand as plain JavaScript (no build step). It uses the panel's own React and its own
// boxes and buttons, so it follows the panel's theme. If the panel ever renames one of those
// parts, the page falls back to a plain version instead of going blank.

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

const API = '/api/client/extensions/orion-subdomains';

const serverId = () => {
    const match = window.location.pathname.match(/\/server\/([^/]+)/);
    return match ? match[1] : '';
};

const xsrf = () => {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
};

const call = async (method, body, path) => {
    const response = await fetch(API + '/servers/' + serverId() + (path || ''), {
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
                    ? 'border-danger/30 bg-danger/20 text-gray-50'
                    : tone === 'good'
                      ? 'border-green-500/30 bg-green-500/20 text-gray-50'
                      : 'border-yellow-500/30 bg-yellow-500/20 text-gray-50'),
        },
        children,
    );

const Address = ({ value }) => {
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
    h(
        'div',
        { className: 'mb-3 flex flex-wrap items-center gap-3' },
        h('span', { className: 'w-32 text-sm text-gray-300' }, label),
        h(Address, { value: String(value) }),
    );

// Bedrock: phones, consoles and the Windows edition. They join a Java server through the free
// plugin Geyser, and always have to type the port.
const Bedrock = ({ data, busy, act }) => {
    const info = data.bedrock;
    if (!info || info.state === 'unknown') return null;
    // a name through TCPShield carries Java only: Bedrock players use the plain address
    const address = data.current && !data.current.protected ? data.current.address : (data.direct_address || data.target_ip);
    let inner;
    if (info.state === 'ready') {
        inner = h(
            'div',
            null,
            h('p', { className: 'mb-4 text-sm' }, 'Bedrock players (phone, console, Windows edition) add this server with:'),
            h(Field, { label: 'Server address', value: address }),
            h(Field, { label: 'Port', value: info.port }),
            h('p', { className: 'mt-4 text-xs text-gray-300' }, 'Bedrock always needs the port typed in, and it is not the same port as for Java. If you changed something just now, restart the server first.'),
        );
    } else if (info.state === 'needs_port') {
        inner = h(
            'div',
            null,
            h(
                'p',
                { className: 'text-sm' },
                'Geyser is on this server, but Bedrock has no port of its own yet, so players cannot join with an address and a port. Bedrock cannot share port ' + info.java_port + ' with Java.',
            ),
            data.may_edit
                ? h(
                      'div',
                      { className: 'mt-6 flex justify-end' },
                      h(ActionButton, { type: 'button', disabled: busy, onClick: () => act('/bedrock/port', 'Bedrock has its own port now. Restart the server, then players can join with the address and port shown below.') }, 'Give Bedrock a port'),
                  )
                : null,
        );
    } else if (info.state === 'installed') {
        inner = h('p', { className: 'text-sm' }, 'Geyser is on this server. Start (or restart) the server once so it can set itself up, then open this page again.');
    } else if (info.can_install) {
        inner = h(
            'div',
            null,
            h(
                'p',
                { className: 'text-sm' },
                'Let players on phones, consoles and the Windows edition join this server. This adds the free add-ons Geyser and Floodgate and gives the server a second port for Bedrock. Bedrock players need no Java account.' + (info.loader === 'fabric' || info.loader === 'neoforge' ? ' The server must have been started once, and be on a Minecraft version Geyser is made for (the newest ones).' : '') + '',
            ),
            data.may_edit
                ? h(
                      'div',
                      { className: 'mt-6 flex justify-end' },
                      h(ActionButton, { type: 'button', disabled: busy, onClick: () => act('/bedrock/install', 'Geyser and Floodgate were added. Restart the server, then Bedrock players can join with the address and port shown below.') }, 'Add Bedrock support'),
                  )
                : null,
        );
    } else {
        inner = h(
            'p',
            { className: 'text-sm' },
            info.loader === 'forge' ? 'Bedrock players join through an add-on called Geyser, and Geyser does not exist for classic Forge. It works on Paper, Purpur, Spigot, Fabric and NeoForge servers.' : 'Bedrock players can join through Geyser. The one-click setup is for Paper, Purpur, Spigot, Fabric and NeoForge servers.',
        );
    }
    return h(Box, { title: 'Bedrock players' }, inner);
};

// A member's own domain: the entries to add where they manage that domain, made for the address
// they typed, each with a mark that says whether the internet already shows it.
const Mark = ({ found }) =>
    h(
        'span',
        { className: 'text-xs ' + (found === true ? 'text-green-400' : found === false ? 'text-yellow-400' : 'text-gray-400') },
        found === true ? 'Found' : found === false ? 'Not found yet' : 'Could not check',
    );

const OwnEntries = ({ entries, busy, recheck }) => {
    const ready = entries.every((entry) => entry.found === true);
    return h(
        'div',
        { className: 'mt-6' },
        h(
            'p',
            { className: 'mb-3 text-sm' },
            ready ? 'Both entries are in place. Players can join with this address.' : 'Add these two entries where you manage your domain:',
        ),
        h(
            'div',
            { className: 'flex flex-col gap-3' },
            entries.map((entry) =>
                h(
                    'div',
                    { key: entry.type, className: 'rounded-ui border border-gray-700 p-3 text-sm' },
                    h('div', { className: 'mb-2 flex flex-wrap items-center justify-between gap-2' }, h('span', { className: 'font-semibold' }, entry.type + ' entry'), h(Mark, { found: entry.found })),
                    h(Field, { label: 'Name', value: entry.name }),
                    entry.type === 'SRV'
                        ? h(
                              'div',
                              null,
                              h(Field, { label: 'Priority', value: entry.priority }),
                              h(Field, { label: 'Weight', value: entry.weight }),
                              h(Field, { label: 'Port', value: entry.port }),
                              h(Field, { label: 'Target', value: entry.target }),
                          )
                        : h(Field, { label: 'Points to', value: entry.value }),
                ),
            ),
        ),
        h(
            'p',
            { className: 'mt-3 text-xs text-gray-300' },
            'On Cloudflare keep the cloud grey (DNS only). New entries can take a few minutes to show. Without the SRV entry players have to type the port too.',
        ),
        h('div', { className: 'mt-4 flex justify-end' }, h(ActionButton, { type: 'button', disabled: busy, onClick: recheck }, 'Check again')),
    );
};

const Subdomain = () => {
    const [data, setData] = useState(null);
    const [failure, setFailure] = useState('');
    const [done, setDone] = useState('');
    const [name, setName] = useState('');
    const [domain, setDomain] = useState('');
    const [busy, setBusy] = useState(false);
    const [asking, setAsking] = useState(false);

    const take = useCallback((result) => {
        setData(result);
        setName(result.current ? result.current.name : '');
        const now = result.current ? result.current.domain : '';
        setDomain(now === 'custom' || result.domains.includes(now) ? now : result.domain || '');
    }, []);

    useEffect(() => {
        call('GET')
            .then(take)
            .catch((error) => setFailure(error.message));
    }, [take]);

    const own = domain === 'custom';
    const clean = (value) => (own ? value.toLowerCase().replace(/[^a-z0-9.-]/g, '') : value.toLowerCase().replace(/[^a-z0-9-]/g, ''));

    const pick = (value) => {
        const current = data && data.current;
        setDomain(value);
        if (current && current.domain === value) setName(current.name);
        else if (value === 'custom' || name.indexOf('.') !== -1) setName('');
    };

    const recheck = () => {
        setBusy(true);
        setFailure('');
        setDone('');
        call('GET', null, '?fresh=1')
            .then(take)
            .catch((error) => setFailure(error.message))
            .then(() => setBusy(false));
    };

    const save = (event) => {
        if (event) event.preventDefault();
        setBusy(true);
        setFailure('');
        setDone('');
        call('POST', { name, domain })
            .then((result) => {
                take(result);
                setDone(own ? 'Saved. Now add the two entries shown below where you manage your domain.' : 'Saved. A new name can take a few minutes before it works everywhere.');
            })
            .catch((error) => setFailure(error.message))
            .then(() => setBusy(false));
    };

    const act = (path, message) => {
        setBusy(true);
        setFailure('');
        setDone('');
        call('POST', null, path)
            .then((result) => {
                take(result);
                setDone(message);
            })
            .catch((error) => setFailure(error.message))
            .then(() => setBusy(false));
    };

    const remove = () => {
        setBusy(true);
        setFailure('');
        setDone('');
        call('DELETE')
            .then((result) => {
                take(result);
                setAsking(false);
                setDone('The name was removed.');
            })
            .catch((error) => setFailure(error.message))
            .then(() => setBusy(false));
    };

    let body;
    if (!data && !failure) {
        body = PanelSpinner ? h(PanelSpinner, { size: 'large', centered: true }) : h('p', { className: 'text-sm' }, 'Loading...');
    } else if (!data) {
        body = h(Note, { tone: 'error' }, failure);
    } else if (!data.enabled) {
        body = h(Note, null, 'Server names are not switched on yet.');
    } else {
        const current = data.current;
        const unchanged = current && current.name === name && current.domain === domain;
        body = h(
            'div',
            { className: 'flex flex-col gap-6 md:gap-10' },
            failure ? h(Note, { tone: 'error' }, failure) : null,
            done ? h(Note, { tone: 'good' }, done) : null,

            h(
                Box,
                { title: 'Address of this server' },
                current
                    ? h(
                          'div',
                          null,
                          h('p', { className: 'mb-3 text-sm' }, 'Players can join with:'),
                          h(Address, { value: current.address }),
                          current.protected
                              ? h('p', { className: 'mt-3 text-xs text-gray-300' }, 'Protected: players on this name come through TCPShield, which keeps attacks away from the server. Minecraft Java only; Bedrock players use the address in the Bedrock box.')
                              : null,
                          h(
                              'p',
                              { className: 'mt-4 text-xs text-gray-300' },
                              'Minecraft Java finds the port by itself. Other programs need the port too: ',
                              h('span', { className: 'text-gray-100' }, current.with_port),
                          ),
                          data.own ? h(OwnEntries, { entries: data.own, busy, recheck }) : null,
                      )
                    : h('p', { className: 'text-sm' }, 'This server has no name yet. Pick one below and players can join without typing a port.'),
            ),

            data.may_edit
                ? h(
                      Box,
                      { title: current ? 'Change the address' : 'Pick a name' },
                      h(
                          'form',
                          { onSubmit: save },
                          h('label', { htmlFor: 'sd-name', className: 'mb-2 block text-sm text-gray-200' }, own ? 'Your address' : 'Name'),
                          h(
                              'div',
                              { className: 'flex flex-wrap items-center gap-2' },
                              h('input', {
                                  id: 'sd-name',
                                  type: 'text',
                                  value: name,
                                  maxLength: own ? 253 : data.rules.max,
                                  autoComplete: 'off',
                                  spellCheck: false,
                                  placeholder: own ? 'play.yourdomain.com' : 'myserver',
                                  onChange: (event) => setName(clean(event.target.value)),
                                  className: 'w-full max-w-xs rounded-ui border border-gray-600 bg-gray-700 p-2 text-sm text-gray-50',
                              }),
                              h(
                                  'select',
                                  {
                                      'aria-label': 'Domain',
                                      value: domain,
                                      onChange: (event) => pick(event.target.value),
                                      className: 'rounded-ui border border-gray-600 bg-gray-700 p-2 text-sm text-gray-50',
                                  },
                                  data.domains.map((entry) => h('option', { key: entry, value: entry }, '.' + entry)),
                                  h('option', { key: 'custom', value: 'custom' }, 'My own domain'),
                              ),
                          ),
                          h(
                              'p',
                              { className: 'mt-2 text-xs text-gray-300' },
                              own
                                  ? 'Type the full address players should use, for example play.yourdomain.com. After saving, this page makes the entries to add where you manage your domain, and checks them.'
                                  : data.rules.min + ' to ' + data.rules.max + ' characters: small letters, digits and dashes. You can change it ' + data.rules.per_day + ' times a day.',
                          ),
                          h(
                              'div',
                              { className: 'mt-6 flex flex-wrap justify-end gap-3' },
                              current && !asking
                                  ? h(ActionButton, { type: 'button', danger: true, disabled: busy, onClick: () => setAsking(true) }, 'Remove name')
                                  : null,
                              current && asking
                                  ? h(ActionButton, { type: 'button', danger: true, disabled: busy, onClick: remove }, 'Yes, remove ' + current.address)
                                  : null,
                              h(ActionButton, { type: 'submit', disabled: busy || !name || unchanged }, current ? 'Change' : 'Save name'),
                          ),
                      ),
                  )
                : h(Note, null, 'Only the owner of this server can set or change its name.'),

            h(Bedrock, { data, busy, act }),
        );
    }

    return PageBlock ? h(PageBlock, { title: 'Subdomain' }, body) : h('div', { className: 'p-4' }, h('h1', { className: 'mb-4 text-4xl' }, 'Subdomain'), body);
};

export default Subdomain;
