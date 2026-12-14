#!/usr/bin/env python3
"""
orion-burst: lets game and bot servers use spare CPU while the machine is quiet, and shares the
CPU fairly while it is busy (Orion Hosting 2.10, 2026-12-09, the owner asked).

It runs on every machine that holds game servers (service "orion-burst"). Every 20 seconds:

  how busy is the machine?   read from /proc/stat (all cores together)
  quiet (under 60%)          every server may use up to TWICE its normal CPU limit
                             (never more than the whole machine)
  busy (over 80%)            every server goes back to its normal limit
  in between                 nothing changes (so limits do not flip back and forth)
  always                     paid servers and the owner's own servers get twice the share of a
                             free server when servers compete for CPU (Docker "CPU shares")

"Normal limit" is the one the panel gives the server (its plan's CPU times 1.5 since 2.10). The
panel says which servers are on this machine, their normal limits and which are paid
(/orion-hosting/sleep/burst). A server with no limit is left alone. The engine puts the
normal limit back by itself whenever a server starts; this helper lifts it again at its next round.

When this helper stops, every server is put back to its normal limit and share.

Since 2.11 it also starts the land building of brand-new worlds: the install of a new Paper, Purpur
or Folia server puts the Chunky plugin in and leaves a file ".orion-pregen" (the radius in blocks).
Once that server has finished its first start ("Done (" in logs/latest.log), the helper asks the
panel (/orion-hosting/sleep/pregen) to type "chunky spawn", "chunky radius N", "chunky start" in its
console, and removes the file. No Chunky in the plugins folder = the file is just removed.

Settings: /etc/orion-sleep.json (the sleep helper's settings: panel address, key, machine number).
Only what ships with Python is used. Runs as root (it changes Docker limits).

  python3 orion-burst.py          run
  python3 orion-burst.py clean    put every server back to normal (also run when the service stops)
  python3 orion-burst.py look     print what it would do, change nothing
"""
import glob
import json
import os
import re
import subprocess
import sys
import time
import urllib.parse
import urllib.request

CONF_FILE = '/etc/orion-sleep.json'
EVERY = 20             # seconds between rounds
ASK_EVERY = 60         # seconds between questions to the panel
QUIET = 60.0           # machine CPU % under which servers may burst
BUSY = 80.0            # machine CPU % over which servers go back to normal
BURST = 2.0            # how many times its normal limit a server may use while quiet
PERIOD = 100000        # the CPU period the engine uses (quota / period = cores)
SHARE_PAID = 2048
SHARE_FREE = 1024      # Docker's default

PREGEN_FILE = '.orion-pregen'
PREGEN_RETRY = 300     # seconds before asking the panel again for the same server

conf = {}
servers = []           # from the panel: [{'uuid', 'cpu', 'paid'}]
pregen_tried = {}      # uuid -> when the panel was last asked
volumes = None
asked_at = 0.0
mode = 'normal'        # 'normal' or 'burst'
cores = os.cpu_count() or 1
last_cpu = None


def log(text):
    print(time.strftime('%Y-%m-%d %H:%M:%S'), text, flush=True)


def ask_panel():
    global servers, asked_at
    url = conf['panel'].rstrip('/') + '/orion-hosting/sleep/burst?' + urllib.parse.urlencode({'node': conf['node']})
    request = urllib.request.Request(url, headers={'Authorization': 'Bearer ' + conf['key'], 'Accept': 'application/json', 'User-Agent': 'orion-burst'})
    try:
        with urllib.request.urlopen(request, timeout=20) as response:
            answer = json.loads(response.read().decode('utf-8'))
        servers = [s for s in answer.get('servers', []) if isinstance(s, dict) and s.get('uuid')]
        asked_at = time.time()
    except Exception as error:      # the panel is away: keep the last list
        log('could not ask the panel: %s' % error)
        asked_at = time.time() - ASK_EVERY + 15


def machine_cpu():
    """Percent of the whole machine in use since the last call (None on the first call)."""
    global last_cpu
    with open('/proc/stat') as f:
        parts = [int(x) for x in f.readline().split()[1:]]
    idle = parts[3] + (parts[4] if len(parts) > 4 else 0)
    total = sum(parts[:8])
    previous, last_cpu = last_cpu, (idle, total)
    if previous is None or total == previous[1]:
        return None
    return 100.0 * (1 - (idle - previous[0]) / (total - previous[1]))


def running():
    """uuid -> (quota, shares) of the panel's containers that are running."""
    out = subprocess.run(['docker', 'ps', '-q', '--filter', 'label=Service=Pterodactyl'], capture_output=True, text=True).stdout.split()
    if not out:
        out = subprocess.run(['docker', 'ps', '-q'], capture_output=True, text=True).stdout.split()
    if not out:
        return {}
    fmt = '{{.Name}} {{.HostConfig.CpuQuota}} {{.HostConfig.CpuShares}}'
    found = {}
    for line in subprocess.run(['docker', 'inspect', '-f', fmt] + out, capture_output=True, text=True).stdout.splitlines():
        bits = line.strip().lstrip('/').split()
        if len(bits) == 3:
            found[bits[0]] = (int(bits[1] or 0), int(bits[2] or 0))
    return found


def wanted(server, burst):
    """(quota, shares) a server should have now."""
    normal = int(server.get('cpu') or 0)
    limit = min(round(normal * BURST), cores * 100) if burst else normal
    return max(1000, limit * PERIOD // 100), SHARE_PAID if server.get('paid') else SHARE_FREE


def apply(burst, dry=False):
    have = running()
    changed = 0
    for server in servers:
        uuid = server['uuid']
        if int(server.get('cpu') or 0) <= 0 or uuid not in have:
            continue        # no limit or not running
        quota, shares = wanted(server, burst)
        if have[uuid] == (quota, shares):
            continue
        if dry:
            print('%s  now quota %s shares %s  ->  quota %s shares %s' % (uuid[:8], have[uuid][0], have[uuid][1], quota, shares))
            continue
        result = subprocess.run(['docker', 'update', '--cpu-period', str(PERIOD), '--cpu-quota', str(quota), '--cpu-shares', str(shares), uuid], capture_output=True, text=True)
        if result.returncode == 0:
            changed += 1
        else:
            log('could not change %s: %s' % (uuid[:8], result.stderr.strip()[:200]))
    return changed


def volumes_dir():
    """Where the engine keeps the servers' files (system: data: in its settings)."""
    global volumes
    if volumes is None:
        volumes = '/var/lib/pterodactyl/volumes'
        for path in ('/etc/reviactyl/config.yml', '/etc/pterodactyl/config.yml'):
            try:
                with open(path) as f:
                    found = re.search(r'^\s+data:\s*(\S+)\s*$', f.read(), re.M)
                if found:
                    volumes = found.group(1).strip('"\'')
                    break
            except OSError:
                pass
    return volumes


def log_says_done(path):
    try:
        with open(path, 'rb') as f:
            f.seek(0, 2)
            f.seek(max(0, f.tell() - 400000))
            return b'Done (' in f.read()
    except OSError:
        return False


def pregen_check():
    """Brand-new worlds that finished their first start: ask the panel to start Chunky."""
    base_dir = volumes_dir()
    have = None
    for server in servers:
        uuid = server['uuid']
        if not re.fullmatch(r'[0-9a-f-]{36}', uuid):
            continue
        base = os.path.join(base_dir, uuid)
        marker = os.path.join(base, PREGEN_FILE)
        if not os.path.isfile(marker) or os.path.islink(marker):
            continue
        if time.time() - pregen_tried.get(uuid, 0) < PREGEN_RETRY:
            continue
        if not glob.glob(os.path.join(base, 'plugins', '[Cc]hunky*.jar')):
            os.remove(marker)       # no Chunky (download failed or removed): nothing to do
            continue
        latest = os.path.join(base, 'logs', 'latest.log')
        try:
            if os.path.getmtime(latest) < os.path.getmtime(marker):
                continue            # not started since the install
        except OSError:
            continue
        if not log_says_done(latest):
            continue                # still starting
        if have is None:
            have = running()
        if uuid not in have:
            continue
        try:
            with open(marker) as f:
                radius = int((f.read(20).strip() or '750'))
        except (OSError, ValueError):
            radius = 750
        pregen_tried[uuid] = time.time()
        url = conf['panel'].rstrip('/') + '/orion-hosting/sleep/pregen?' + urllib.parse.urlencode({'node': conf['node'], 'uuid': uuid, 'radius': max(100, min(radius, 2000))})
        request = urllib.request.Request(url, headers={'Authorization': 'Bearer ' + conf['key'], 'Accept': 'application/json', 'User-Agent': 'orion-burst'})
        try:
            with urllib.request.urlopen(request, timeout=20) as response:
                answer = json.loads(response.read().decode('utf-8'))
        except Exception as error:
            log('could not ask the panel to build the land of %s: %s' % (uuid[:8], error))
            continue
        if answer.get('ok'):
            os.remove(marker)
            log('%s: new world, the land around spawn is being built' % uuid[:8])
        elif answer.get('why') == 'no such server on that machine':
            os.remove(marker)
        else:
            log('%s: land building not started (%s), trying again later' % (uuid[:8], answer.get('why')))


def main():
    global conf, mode
    with open(CONF_FILE) as f:
        conf = json.load(f)
    what = sys.argv[1] if len(sys.argv) > 1 else 'run'
    ask_panel()
    if what == 'clean':
        log('put back to normal: %d server(s)' % apply(False))
        return
    if what == 'look':
        machine_cpu()
        time.sleep(2)
        use = machine_cpu() or 0
        burst = use < QUIET
        print('machine CPU %.0f%% of %d cores -> %s' % (use, cores, 'burst (up to %.0fx)' % BURST if burst else 'normal'))
        for s in servers:
            print('%s  normal limit %s%%  %s' % (s['uuid'][:8], s.get('cpu'), 'paid' if s.get('paid') else 'free'))
        apply(burst, dry=True)
        return
    log('running on machine %s with %d cores' % (conf.get('node'), cores))
    machine_cpu()
    while True:
        time.sleep(EVERY)
        if time.time() - asked_at >= ASK_EVERY:
            ask_panel()
        try:
            pregen_check()
        except Exception as error:      # never let this stop the CPU part
            log('land building check failed: %s' % error)
        use = machine_cpu()
        if use is None:
            continue
        before = mode
        if use < QUIET:
            mode = 'burst'
        elif use > BUSY:
            mode = 'normal'
        if mode != before:
            log('machine CPU %.0f%%: servers %s' % (use, 'may burst' if mode == 'burst' else 'back to their normal limits'))
        changed = apply(mode == 'burst')
        if changed and mode == before:
            log('set the limits of %d server(s) that (re)started' % changed)


if __name__ == '__main__':
    main()
