#!/usr/bin/env python3
"""
orion-sleep: the helper that puts empty Minecraft servers to sleep and wakes them up.

It runs on every machine that holds game servers (service "orion-sleep"). It does nothing until
"Sleeping" is switched on in the panel (Admin -> Hosting -> Settings), and then only for servers
on plans the owner ticked. The panel decides WHICH servers; this program only looks and reports:

  every 30 seconds   ask each watched server how many players are on it (the same question the
                     Minecraft server list asks). Empty for the minutes set in the panel: tell the
                     panel, which stops the server the normal way.
  while one sleeps   connections to its port are answered here instead: the server list shows
                     "Sleeping", and someone who tries to join gets "Waking up, join again in a
                     minute" while the panel starts the server.
  started by hand    the moment a sleeping server runs again, its port is given back to it.

How a sleeping server's port gets here: one firewall line per sleeping server sends new
connections for that port to this program's own port (25400). The lines live in a list of their
own ("ORION_SLEEP") that is emptied when this program stops, so a stopped helper can never
keep a port away from a server. Nothing else in the firewall is touched.

Settings: /etc/orion-sleep.json  {"panel": "https://...", "key": "...", "node": 1, "port": 25400}
Only what ships with Python is used. Runs as root (it reads Docker and sets firewall lines).

  python3 orion-sleep.py          run
  python3 orion-sleep.py clean    take our firewall lines out again (also run when the service stops)
  python3 orion-sleep.py look     ask the panel once and print what it would watch
"""
import json
import signal
import socket
import struct
import subprocess
import sys
import threading
import time
import urllib.parse
import urllib.request

CONF_FILE = '/etc/orion-sleep.json'
CHAIN = 'ORION_SLEEP'
SO_ORIGINAL_DST = 80
STOP_GRACE = 150      # seconds a server gets to shut down after the panel sent "stop"
WAKE_GRACE = 240      # seconds a server gets to come up after a wake
ASK_EVERY = 20        # seconds between questions to the panel
COUNT_EVERY = 30      # seconds between player counts of one server

conf = {}
lock = threading.Lock()
settings = {'on': False, 'minutes': 15, 'wake': True, 'motd': 'Sleeping. Join to wake it up.', 'kick': 'Waking the server up. Join again in about a minute.'}
servers = {}          # uuid -> what the panel said (name, port, asleep) plus our own notes
by_port = {}          # port -> uuid, for sleeping servers we answer for
rules = set()         # ports that have a firewall line right now


def log(text):
    print(time.strftime('%Y-%m-%d %H:%M:%S'), text, flush=True)


# ---------------------------------------------------------------- the panel

def panel(path, **query):
    url = conf['panel'].rstrip('/') + '/orion-hosting/sleep/' + path + '?' + urllib.parse.urlencode(query)
    request = urllib.request.Request(url, headers={'Authorization': 'Bearer ' + conf['key'], 'Accept': 'application/json', 'User-Agent': 'orion-sleep'})
    with urllib.request.urlopen(request, timeout=20) as response:
        return json.loads(response.read().decode('utf-8'))


def tell(uuid, what, by=''):
    try:
        answer = panel('event', uuid=uuid, what=what, by=by)
    except Exception as error:          # the panel is away: try again at the next round
        log('could not tell the panel "%s" for %s: %s' % (what, uuid[:8], error))
        return False
    if not answer.get('ok'):
        log('the panel said no to "%s" for %s: %s' % (what, uuid[:8], answer.get('why', '?')))
    return bool(answer.get('ok'))


def ask():
    """Reads the list from the panel into `servers`, keeping our own notes on servers we already know."""
    data = panel('list', node=conf['node'])
    now = time.time()
    with lock:
        for key in ('on', 'minutes', 'wake', 'motd', 'kick'):
            if key in data:
                settings[key] = data[key]
        fresh = {}
        for item in data.get('servers', []):
            old = servers.get(item['uuid'], {})
            entry = {
                'name': item['name'], 'port': int(item['port']), 'asleep': bool(item['asleep']),
                'asleep_since': now - int(item.get('asleep_for', 0)) if item['asleep'] else 0,
                'empty_since': old.get('empty_since', 0), 'counted_at': old.get('counted_at', 0),
                'waking_since': old.get('waking_since', 0), 'players': old.get('players'),
            }
            if entry['asleep']:
                entry['empty_since'] = 0
            fresh[item['uuid']] = entry
        # a server we just woke is not in the panel's "asleep" list any more, but we still answer
        # for its port until it runs
        for uuid, old in servers.items():
            if uuid not in fresh and old.get('waking_since') and now - old['waking_since'] < WAKE_GRACE:
                fresh[uuid] = old
        servers.clear()
        servers.update(fresh)


# ---------------------------------------------------------------- docker and the game

def container(uuid):
    """(is it running, its address inside the machine)"""
    try:
        out = subprocess.run(['docker', 'inspect', '--format', '{{.State.Running}} {{range .NetworkSettings.Networks}}{{.IPAddress}} {{end}}', uuid],
                             capture_output=True, text=True, timeout=10)
    except Exception:
        return False, ''
    if out.returncode != 0:
        return False, ''
    parts = out.stdout.split()
    return (len(parts) > 0 and parts[0] == 'true'), (parts[1] if len(parts) > 1 else '')


def varint(number):
    out = b''
    number &= 0xFFFFFFFF
    while True:
        byte = number & 0x7F
        number >>= 7
        out += bytes([byte | (0x80 if number else 0)])
        if not number:
            return out


def text(value):
    raw = value.encode('utf-8')
    return varint(len(raw)) + raw


def packet(number, body=b''):
    data = varint(number) + body
    return varint(len(data)) + data


def read_exact(sock, count):
    data = b''
    while len(data) < count:
        chunk = sock.recv(count - len(data))
        if not chunk:
            raise ConnectionError('closed')
        data += chunk
    return data


def read_varint(sock):
    number = 0
    for shift in range(0, 35, 7):
        byte = read_exact(sock, 1)[0]
        number |= (byte & 0x7F) << shift
        if not byte & 0x80:
            return number
    raise ValueError('number too long')


def take_varint(data, at):
    number = 0
    for shift in range(0, 35, 7):
        byte = data[at]
        at += 1
        number |= (byte & 0x7F) << shift
        if not byte & 0x80:
            return number, at
    raise ValueError('number too long')


def players_on(address, port):
    """How many players the server says it has, or None when it does not answer (starting, crashed, not Minecraft)."""
    try:
        with socket.create_connection((address, port), timeout=4) as sock:
            sock.settimeout(4)
            sock.sendall(packet(0, varint(765) + text('localhost') + struct.pack('!H', port) + varint(1)) + packet(0))
            length = read_varint(sock)
            if length <= 0 or length > 2000000:
                return None
            data = read_exact(sock, length)
            _, at = take_varint(data, 0)
            size, at = take_varint(data, at)
            status = json.loads(data[at:at + size].decode('utf-8', 'replace'))
            return int(status.get('players', {}).get('online', 0))
    except Exception:
        return None


# ---------------------------------------------------------------- the firewall lines

def iptables(*args):
    return subprocess.run(['iptables', '-w', '5'] + list(args), capture_output=True, text=True).returncode == 0


def input_rule():
    return ['-p', 'tcp', '--dport', str(conf['port']), '-m', 'conntrack', '--ctstate', 'DNAT', '-j', 'ACCEPT']


def firewall_setup():
    iptables('-t', 'nat', '-N', CHAIN)
    if not iptables('-t', 'nat', '-C', 'PREROUTING', '-j', CHAIN):
        iptables('-t', 'nat', '-I', 'PREROUTING', '1', '-j', CHAIN)
    # our own port only takes connections that were sent here by one of our lines
    if not iptables('-C', 'INPUT', *input_rule()):
        iptables('-I', 'INPUT', '1', *input_rule())


def firewall_set(ports):
    """Makes the lines match `ports` exactly."""
    global rules
    ports = set(ports)
    if ports == rules:
        return
    iptables('-t', 'nat', '-F', CHAIN)
    for port in sorted(ports):
        # only connections meant for this machine (not a game server reaching out to another one)
        iptables('-t', 'nat', '-A', CHAIN, '-p', 'tcp', '--dport', str(port), '-m', 'addrtype', '--dst-type', 'LOCAL', '-j', 'REDIRECT', '--to-ports', str(conf['port']))
    for port in sorted(ports - rules):
        log('port %d now answers "sleeping"' % port)
    for port in sorted(rules - ports):
        log('port %d is given back to its server' % port)
    rules = ports


def firewall_clean():
    global rules
    rules = set()
    iptables('-t', 'nat', '-F', CHAIN)
    while iptables('-t', 'nat', '-D', 'PREROUTING', '-j', CHAIN):
        pass
    iptables('-t', 'nat', '-X', CHAIN)
    while iptables('-D', 'INPUT', *input_rule()):
        pass


# ---------------------------------------------------------------- answering for sleeping servers

def original_port(sock):
    data = sock.getsockopt(socket.SOL_IP, SO_ORIGINAL_DST, 16)
    return struct.unpack('!H', data[2:4])[0]


def answer(sock):
    try:
        sock.settimeout(8)
        port = original_port(sock)
        with lock:
            uuid = by_port.get(port)
            entry = dict(servers.get(uuid, {})) if uuid else None
            motd, kick = str(settings['motd']), str(settings['kick'])
        if entry is None:
            return
        first = read_exact(sock, 1)
        if first[0] == 0xFE:
            return                          # the very old kind of server-list question: no answer
        length = first[0] & 0x7F
        shift = 7
        while first[0] & 0x80:
            first = read_exact(sock, 1)
            length |= (first[0] & 0x7F) << shift
            shift += 7
            if shift > 21:
                return
        if length <= 0 or length > 1024:
            return
        data = read_exact(sock, length)
        number, at = take_varint(data, 0)
        if number != 0:
            return
        protocol, at = take_varint(data, at)
        size, at = take_varint(data, at)
        at += size + 2                      # the address and port the player typed
        step, at = take_varint(data, at)

        waking = entry.get('waking_since', 0) > 0
        if step == 1:                       # the server list asks
            status = {
                'version': {'name': 'Waking up' if waking else 'Sleeping', 'protocol': protocol},
                'players': {'max': 0, 'online': 0},
                'description': {'text': kick if waking else motd},
            }
            read_exact(sock, read_varint(sock))
            sock.sendall(packet(0, text(json.dumps(status))))
            size = read_varint(sock)        # the "ping": sent back as it came
            body = read_exact(sock, size)
            sock.sendall(varint(size) + body)
            return
        # someone joins
        name = ''
        try:
            size = read_varint(sock)
            if 0 < size <= 512:
                body = read_exact(sock, size)
                number, at = take_varint(body, 0)
                size, at = take_varint(body, at)
                name = body[at:at + size].decode('utf-8', 'replace')[:16]
        except Exception:
            pass
        sock.sendall(packet(0, text(json.dumps({'text': kick}))))
        wake(uuid, name)
    except Exception:
        pass
    finally:
        try:
            sock.close()
        except Exception:
            pass


def wake(uuid, name):
    with lock:
        entry = servers.get(uuid)
        if entry is None or (entry.get('waking_since') and time.time() - entry['waking_since'] < 90):
            return
        entry['waking_since'] = time.time()
        label = entry['name']
    log('%s knocks at "%s": waking it up' % (name or 'someone', label))
    if not tell(uuid, 'wake', name):
        with lock:
            if uuid in servers:
                servers[uuid]['waking_since'] = 0


def listen():
    sock = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    sock.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    sock.bind(('0.0.0.0', conf['port']))
    sock.listen(64)
    while True:
        try:
            client, _ = sock.accept()
        except Exception:
            time.sleep(1)
            continue
        if threading.active_count() > 80:    # somebody is hammering the port
            client.close()
            continue
        threading.Thread(target=answer, args=(client,), daemon=True).start()


# ---------------------------------------------------------------- the round

def round_once():
    now = time.time()
    with lock:
        snapshot = {uuid: dict(entry) for uuid, entry in servers.items()}
        on, minutes, wake_on = bool(settings['on']), max(3, int(settings['minutes'])), bool(settings['wake'])
    ports = {}
    for uuid, entry in snapshot.items():
        running, address = container(uuid)
        change = {}
        if entry['waking_since']:
            if running or now - entry['waking_since'] > WAKE_GRACE:
                change['waking_since'] = 0
                change['asleep'] = False
            else:
                ports[entry['port']] = uuid
        elif entry['asleep']:
            if not running:
                if wake_on:
                    ports[entry['port']] = uuid
            elif now - entry['asleep_since'] > STOP_GRACE:
                # it runs although it should sleep: its owner started it by hand
                log('"%s" runs again (started by hand)' % entry['name'])
                tell(uuid, 'awake')
                change['asleep'] = False
        elif on and running and address and now - entry['counted_at'] >= COUNT_EVERY:
            count = players_on(address, entry['port'])
            change['counted_at'] = now
            change['players'] = count
            if count == 0:
                since = entry['empty_since'] or now
                change['empty_since'] = since
                if now - since >= minutes * 60:
                    log('"%s" has been empty for %d minutes: asking the panel to put it to sleep' % (entry['name'], minutes))
                    if tell(uuid, 'sleep'):
                        change.update(asleep=True, asleep_since=now, empty_since=0)
                    else:
                        change['empty_since'] = now       # asked and refused: not again for a while
            else:
                change['empty_since'] = 0
        elif not running:
            change['empty_since'] = 0
        if change:
            with lock:
                if uuid in servers:
                    servers[uuid].update(change)
    with lock:
        by_port.clear()
        by_port.update(ports)
    # No sleeping server: no firewall lines at all. The lines exist only while a server sleeps.
    if ports:
        firewall_setup()
        firewall_set(ports.keys())
    elif rules:
        firewall_clean()
        log('nothing sleeps: firewall lines taken away')


def main():
    global conf
    with open(CONF_FILE) as handle:
        conf = json.load(handle)
    conf.setdefault('port', 25400)
    conf['port'] = int(conf['port'])
    command = sys.argv[1] if len(sys.argv) > 1 else 'run'
    if command == 'clean':
        firewall_clean()
        return
    if command == 'look':
        ask()
        print(json.dumps({'settings': settings, 'servers': servers}, indent=2))
        return
    signal.signal(signal.SIGTERM, lambda *_: sys.exit(0))      # so the lines below "finally" also run when the service is stopped
    firewall_clean()                  # leftovers of an earlier run
    threading.Thread(target=listen, daemon=True).start()
    log('started: machine %s, panel %s' % (conf['node'], conf['panel']))
    asked = 0
    failed = False
    try:
        while True:
            if time.time() - asked >= ASK_EVERY:
                try:
                    ask()
                    if failed:
                        log('the panel answers again')
                    failed = False
                except Exception as error:
                    if not failed:
                        log('the panel does not answer (%s): carrying on with what is known' % error)
                    failed = True
                asked = time.time()
            round_once()
            time.sleep(5)
    finally:
        firewall_clean()


if __name__ == '__main__':
    main()
