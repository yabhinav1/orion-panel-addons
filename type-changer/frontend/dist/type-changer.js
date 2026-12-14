// Server Type Changer: the "Server Type" page inside a server.
// Written by hand as plain JavaScript (no build step). It uses the panel's own React and its own
// boxes, buttons and dialogs, so it follows the panel's theme. If the panel ever renames one of
// those parts, the page falls back to a plain version instead of going blank.

const React = window.React;
if (!React) throw new Error('window.React is not available for extension module rendering.');

const h = React.createElement;
const { useState, useEffect, useMemo, useCallback } = React;
const MODULES = window.__REVIACTYL_MODULES || {};
const part = (key, name) => {
    const mod = MODULES[key];
    if (!mod) return null;
    return name ? mod[name] || null : mod.default || null;
};

const PageBlock = part('reviactyl/elements/ServerContentBlock');
const GreyBox = part('reviactyl/elements/TitledGreyBox');
const PanelButton = part('reviactyl/components/button/index', 'Button');
const PanelDialog = part('reviactyl/elements/dialog/index', 'Dialog');
const PanelSelect = part('reviactyl/elements/Select');
const PanelLabel = part('reviactyl/elements/Label');
const PanelSpinner = part('reviactyl/elements/Spinner');

const API = '/api/client/extensions/type-changer';

const serverId = () => {
    const match = window.location.pathname.match(/\/server\/([^/]+)/);
    return match ? match[1] : '';
};

const xsrf = () => {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
};

const call = async (method, path, body) => {
    const response = await fetch(API + path, {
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

// ---- small pieces, each with a plain fallback ----

const Box = ({ title, children }) =>
    GreyBox
        ? h(GreyBox, { title }, children)
        : h(
              'div',
              { className: 'rounded-ui border border-gray-700 bg-gray-800' },
              h('div', { className: 'p-3 text-sm font-semibold' }, title),
              h('div', { className: 'p-3' }, children),
          );

const Label = (props) =>
    PanelLabel ? h(PanelLabel, props) : h('label', { ...props, className: 'mb-1 block text-sm text-gray-200' });

const Select = (props) =>
    PanelSelect
        ? h(PanelSelect, props)
        : h('select', { ...props, className: 'w-full rounded-ui border border-gray-600 bg-gray-700 p-2 text-sm' });

const ActionButton = ({ danger, quiet, ...props }) => {
    if (PanelButton) {
        const Kind = danger ? PanelButton.Danger : quiet ? PanelButton.Text : PanelButton;
        return h(Kind || PanelButton, props);
    }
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

const Confirm = ({ open, title, confirm, busy, onClose, onConfirmed, children }) => {
    if (PanelDialog && PanelDialog.Confirm) {
        return h(
            PanelDialog.Confirm,
            { open, title, confirm, confirmLoading: busy, confirmDisabled: busy, onClose, onConfirmed },
            children,
        );
    }
    if (!open) return null;
    return h(
        'div',
        { className: 'mt-4 rounded-ui border border-danger/40 p-4' },
        h('p', { className: 'mb-2 font-semibold' }, title),
        children,
        h(
            'div',
            { className: 'mt-4 flex justify-end gap-2' },
            h(ActionButton, { quiet: true, onClick: onClose }, 'Cancel'),
            h(ActionButton, { danger: true, disabled: busy, onClick: onConfirmed }, confirm),
        ),
    );
};

// ---- the page ----

const TypeChanger = () => {
    const [data, setData] = useState(null);
    const [failure, setFailure] = useState('');
    const [eggId, setEggId] = useState('');
    const [image, setImage] = useState('');
    const [wipe, setWipe] = useState(null); // null = not chosen yet, true = delete files, false = keep files
    const [asking, setAsking] = useState(false);
    const [busy, setBusy] = useState(false);
    const [done, setDone] = useState('');
    const [hidden, setHidden] = useState([]);
    const [saved, setSaved] = useState('');

    const load = useCallback(() => {
        call('GET', '/servers/' + serverId())
            .then((result) => {
                setData(result);
                setHidden(result.types.filter((type) => type.hidden).map((type) => type.id));
            })
            .catch((error) => setFailure(error.message));
    }, []);

    useEffect(load, [load]);

    const current = data && data.current;
    const choices = useMemo(
        () => (data ? data.types.filter((type) => !current || type.id !== current.id) : []),
        [data, current],
    );
    const groups = useMemo(() => {
        const out = [];
        for (const type of choices) {
            let group = out.find((entry) => entry.name === type.group);
            if (!group) out.push((group = { name: type.group, types: [] }));
            group.types.push(type);
        }
        return out;
    }, [choices]);
    const duplicates = useMemo(() => {
        const seen = {};
        for (const type of data ? data.types : []) seen[type.name] = (seen[type.name] || 0) + 1;
        return seen;
    }, [data]);
    const nameOf = (type) => (duplicates[type.name] > 1 ? type.name + ' (no. ' + type.id + ')' : type.name);
    const picked = choices.find((type) => String(type.id) === String(eggId)) || null;

    const pick = (value) => {
        setEggId(value);
        setFailure('');
        const type = choices.find((entry) => String(entry.id) === String(value));
        setImage(type && type.images[0] ? type.images[0].image : '');
        // keeping or deleting the files is the owner's call every time: nothing is pre-selected
        setWipe(null);
    };

    const change = () => {
        setBusy(true);
        setFailure('');
        call('POST', '/servers/' + serverId() + '/change', { egg_id: Number(eggId), image, wipe: wipe === true })
            .then(() => {
                setAsking(false);
                setDone('The server is now being set up as ' + (picked ? picked.name : 'the new type') + '. This takes a minute or two.');
                window.setTimeout(() => window.location.assign('/server/' + serverId()), 2500);
            })
            .catch((error) => {
                setAsking(false);
                setFailure(error.message);
            })
            .then(() => setBusy(false));
    };

    const toggle = (id) => {
        setSaved('');
        setHidden((list) => (list.includes(id) ? list.filter((entry) => entry !== id) : list.concat(id)));
    };

    const saveList = () => {
        setSaved('');
        setFailure('');
        call('PUT', '/settings', { hidden })
            .then(() => {
                setSaved('Saved.');
                load();
            })
            .catch((error) => setFailure(error.message));
    };

    let body;
    if (!data && !failure) {
        body = PanelSpinner ? h(PanelSpinner, { size: 'large', centered: true }) : h('p', { className: 'text-sm' }, 'Loading...');
    } else if (!data) {
        body = h(Note, { tone: 'error' }, failure);
    } else {
        body = h(
            'div',
            { className: 'flex flex-col gap-6 md:gap-10' },
            failure ? h(Note, { tone: 'error' }, failure) : null,
            done ? h(Note, { tone: 'good' }, done) : null,

            h(
                Box,
                { title: 'Current type' },
                h(
                    'p',
                    { className: 'text-sm' },
                    'This server is a ',
                    h('strong', { className: 'font-medium' }, current ? current.name : 'unknown type'),
                    current ? ' server (' + current.group + ').' : '.',
                ),
                current && current.description
                    ? h('p', { className: 'mt-2 text-xs text-gray-300' }, current.description)
                    : null,
            ),

            h(
                Box,
                { title: 'Change type' },
                choices.length === 0
                    ? h('p', { className: 'text-sm' }, 'No other server types are offered right now.')
                    : h(
                          'div',
                          null,
                          h(
                              'div',
                              { className: 'grid gap-6 md:grid-cols-2' },
                              h(
                                  'div',
                                  null,
                                  h(Label, { htmlFor: 'tc-type' }, 'New type'),
                                  h(
                                      Select,
                                      { id: 'tc-type', value: eggId, onChange: (event) => pick(event.target.value) },
                                      h('option', { value: '' }, 'Choose a type...'),
                                      groups.map((group) =>
                                          h(
                                              'optgroup',
                                              { key: group.name, label: group.name },
                                              group.types.map((type) =>
                                                  h(
                                                      'option',
                                                      { key: type.id, value: type.id },
                                                      nameOf(type) + (type.hidden ? ' (hidden from members)' : ''),
                                                  ),
                                              ),
                                          ),
                                      ),
                                  ),
                                  picked && picked.description
                                      ? h('p', { className: 'mt-2 text-xs text-gray-300' }, picked.description)
                                      : null,
                              ),
                              picked && picked.images.length > 1
                                  ? h(
                                        'div',
                                        null,
                                        h(Label, { htmlFor: 'tc-image' }, 'Version'),
                                        h(
                                            Select,
                                            { id: 'tc-image', value: image, onChange: (event) => setImage(event.target.value) },
                                            picked.images.map((entry) => h('option', { key: entry.image, value: entry.image }, entry.label)),
                                        ),
                                        h('p', { className: 'mt-2 text-xs text-gray-300' }, 'You can change this later on the Startup page.'),
                                    )
                                  : null,
                          ),
                          picked
                              ? h(
                                    'fieldset',
                                    { className: 'mt-6' },
                                    h('legend', { className: 'mb-2 text-sm font-medium' }, 'What should happen to the files that are on this server now?'),
                                    [
                                        [false, 'Keep my files', 'Right when you stay with the same kind of server, for example a Minecraft world when moving from Paper to Forge. The installer of the new type may overwrite some files.'],
                                        [true, 'Delete all files first', 'Right when the new type is a different kind of server, for example a Python bot becoming a Node.js bot. Deleted files cannot be brought back: make a backup first if you need them.'],
                                    ].map(([value, title, hint]) =>
                                        h(
                                            'label',
                                            { key: String(value), className: 'mt-2 flex cursor-pointer items-start gap-3 text-sm' },
                                            h('input', { type: 'radio', name: 'tc-files', className: 'mt-1', checked: wipe === value, onChange: () => setWipe(value) }),
                                            h('span', null, h('strong', { className: 'font-medium' }, title), h('span', { className: 'block text-xs text-gray-300' }, hint)),
                                        ),
                                    ),
                                )
                              : null,
                          h(
                              'p',
                              { className: 'mt-6 text-sm' },
                              'Changing the type stops the server and installs the new type. Memory, CPU, disk space, ports and backups stay the same. The startup settings are reset to those of the new type.',
                          ),
                          h(
                              'div',
                              { className: 'mt-6 text-right' },
                              h(ActionButton, { danger: true, disabled: !picked || wipe === null || busy || Boolean(done), onClick: () => setAsking(true) }, 'Change type'),
                          ),
                          h(
                              Confirm,
                              {
                                  open: asking,
                                  title: 'Change this server to ' + (picked ? picked.name : '') + '?',
                                  confirm: wipe ? 'Delete files and change' : 'Change type',
                                  busy,
                                  onClose: () => setAsking(false),
                                  onConfirmed: change,
                              },
                              wipe
                                  ? 'The server will be stopped, ALL of its files will be deleted, and it will be installed again as ' + (picked ? picked.name : '') + '. This cannot be undone.'
                                  : 'The server will be stopped and installed again as ' + (picked ? picked.name : '') + '. Your files are kept, but the installer of the new type may overwrite some of them.',
                          ),
                      ),
            ),

            data.is_admin
                ? h(
                      Box,
                      { title: 'Types members can pick (only you see this)' },
                      h(
                          'p',
                          { className: 'mb-4 text-sm' },
                          'Ticked types are offered on this page to every server owner. Unticked ones are hidden from members. As administrator you can always pick any type. This list is the same for all servers.',
                      ),
                      h(
                          'div',
                          { className: 'grid gap-2 md:grid-cols-2' },
                          data.types.map((type) =>
                              h(
                                  'label',
                                  { key: type.id, className: 'flex cursor-pointer items-center gap-3 text-sm' },
                                  h('input', { type: 'checkbox', checked: !hidden.includes(type.id), onChange: () => toggle(type.id) }),
                                  h('span', null, nameOf(type), h('span', { className: 'text-xs text-gray-400' }, '  ' + type.group)),
                              ),
                          ),
                      ),
                      h(
                          'div',
                          { className: 'mt-6 flex items-center justify-end gap-4' },
                          saved ? h('span', { className: 'text-sm text-gray-300', role: 'status' }, saved) : null,
                          h(ActionButton, { onClick: saveList }, 'Save list'),
                      ),
                  )
                : null,
        );
    }

    return PageBlock ? h(PageBlock, { title: 'Server Type' }, body) : h('div', { className: 'p-4' }, h('h1', { className: 'mb-4 text-4xl' }, 'Server Type'), body);
};

export default TypeChanger;
