#!/usr/bin/env python3
"""
orion-store: sends backups to the members' own storage (a bucket or their Google Drive).

It runs on every machine that holds game servers (service "orion-store"). Every 30 seconds it asks
the panel whether a server on this machine has a backup waiting (OrionHostingStore.php). If so:

  1. it checks the size of the server's folder (more than the panel's limit: not sent)
  2. packs the folder (tar + gzip, at the lowest CPU and disk priority) and streams it straight to
     the member's storage with rclone: nothing is written to this machine's disk
  3. keeps only the newest copies there (the number the member picked); only files with our own
     name pattern in our own folder are ever deleted
  4. tells the panel how it went

The member's keys come from the panel for that one job and are handed to rclone in its environment
only (never written to disk). One job at a time.

Settings: /etc/orion-store.json  {"panel": "https://...", "key": "...", "node": 1}
Needs: python3, tar, gzip, rclone (sudo apt-get install -y rclone). Runs as root (reads the servers' folders).

  python3 orion-store.py         run
  python3 orion-store.py look    ask the panel once (takes no job) and print the answer
"""
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import threading
import time
import urllib.parse
import urllib.request

CONF_FILE = '/etc/orion-store.json'
AGENT_CONF = '/etc/reviactyl/config.yml'
ASK_EVERY = 30
MAX_SECONDS = 6 * 3600
OURS = re.compile(r'^\d{4}-\d{2}-\d{2}_\d{4}(-now)?-[a-z0-9-]+\.tar\.gz$')

conf = {}


def log(text):
    print(time.strftime('%Y-%m-%d %H:%M:%S'), text, flush=True)


def panel(path, **query):
    query['node'] = conf['node']
    url = conf['panel'].rstrip('/') + '/orion-hosting/store/' + path + '?' + urllib.parse.urlencode(query)
    request = urllib.request.Request(url, headers={'Authorization': 'Bearer ' + conf['key'], 'Accept': 'application/json', 'User-Agent': 'orion-store'})
    with urllib.request.urlopen(request, timeout=30) as response:
        return json.loads(response.read().decode('utf-8'))


def tell(job, ok, size=0, note=''):
    for attempt in range(10):
        try:
            panel('done', job=job, ok=1 if ok else 0, size=size, note=note[:180])
            return
        except Exception as error:
            log('could not tell the panel about job %s (%s), trying again' % (job, error))
            time.sleep(30)


def volumes():
    """Where the agent keeps the servers' folders."""
    try:
        with open(AGENT_CONF) as handle:
            for line in handle:
                match = re.match(r'^\s+data:\s*["\']?([^"\'\s]+)', line)
                if match:
                    return match.group(1)
    except Exception:
        pass
    return '/var/lib/pterodactyl/volumes'


def folder_size(path):
    out = subprocess.run(['du', '-sb', path], capture_output=True, text=True, timeout=900)
    return int(out.stdout.split()[0]) if out.returncode == 0 and out.stdout else 0


def short(text):
    """The last meaningful line of rclone's complaint, without anything that looks like a key."""
    lines = [line.strip() for line in (text or '').splitlines() if line.strip()]
    line = lines[-1] if lines else ''
    line = re.sub(r'^\d{4}/\d{2}/\d{2} \d{2}:\d{2}:\d{2} (ERROR|NOTICE|CRITICAL|Failed to \w+)\s*:?\s*', '', line)
    line = re.sub(r'(?i)(token|secret|key|signature|credential)[^ ]*', r'\1 (hidden)', line)
    return line[:150]


def explain(text):
    low = (text or '').lower()
    if 'accessdenied' in low or 'access denied' in low or '403' in low:
        return 'Your storage said no (access denied). Check that the key can still write to the bucket.'
    if 'invalidaccesskeyid' in low or 'signaturedoesnotmatch' in low or 'invalid_grant' in low or 'unauthorized' in low or '401' in low:
        return 'Your storage does not take the key any more. Connect it again on Manage.'
    if 'nosuchbucket' in low:
        return 'The bucket is not there any more.'
    if 'quota' in low or 'storagequotaexceeded' in low or 'insufficient' in low or 'cap exceeded' in low:
        return 'Your storage is full.'
    return 'The upload failed: ' + (short(text) or 'no reason given') + '.'


def run_job(job):
    source = os.path.join(volumes(), job['uuid'])
    if not re.match(r'^[0-9a-f-]{36}$', job['uuid']) or not os.path.isdir(source):
        return False, 0, 'The server\'s files were not found on its machine.'
    size = folder_size(source)
    if size > int(job['max_gb']) * 1073741824:
        return False, 0, 'Its files take %.1f GB; backups to your storage go up to %d GB.' % (size / 1073741824, int(job['max_gb']))

    home = tempfile.mkdtemp(prefix='orion-store-')
    os.chmod(home, 0o700)
    env = dict(os.environ)
    env.update({k: str(v) for k, v in job['env'].items()})
    env['RCLONE_CONFIG'] = os.path.join(home, 'rclone.conf')     # an empty one of our own, deleted after
    env['HOME'] = home
    target = 'DEST:' + job['dir'].strip('/')
    common = ['--retries', '3', '--low-level-retries', '10', '--contimeout', '30s', '--timeout', '5m', '--stats', '0', '-q']
    try:
        tar = subprocess.Popen(['nice', '-n', '19', 'ionice', '-c', '3', 'tar', '-C', source, '-czf', '-',
                                '--warning=no-file-changed', '--warning=no-file-removed', '--warning=no-file-shrank', '.'],
                               stdout=subprocess.PIPE, stderr=subprocess.PIPE)
        up = subprocess.Popen(['nice', '-n', '10', 'rclone', 'rcat', target + '/' + job['file'],
                               '--s3-chunk-size', '16M', '--s3-upload-concurrency', '2', '--drive-chunk-size', '16M'] + common,
                              stdin=subprocess.PIPE, stderr=subprocess.PIPE, env=env)
        sent = [0]
        errors = {}

        def drain(name, stream):
            errors[name] = stream.read().decode('utf-8', 'replace')[-4000:]

        threads = [threading.Thread(target=drain, args=('tar', tar.stderr), daemon=True), threading.Thread(target=drain, args=('up', up.stderr), daemon=True)]
        for thread in threads:
            thread.start()
        started = time.time()
        broken = False
        while True:
            chunk = tar.stdout.read(1048576)
            if not chunk:
                break
            try:
                up.stdin.write(chunk)
            except BrokenPipeError:
                broken = True
                break
            sent[0] += len(chunk)
            if time.time() - started > MAX_SECONDS:
                tar.kill()
                up.kill()
                return False, 0, 'It took longer than 6 hours and was stopped.'
        if broken:
            tar.kill()
        try:
            up.stdin.close()
        except Exception:
            pass
        tar_code = tar.wait()
        up_code = up.wait()
        for thread in threads:
            thread.join(5)
        if up_code != 0:
            return False, sent[0], explain(errors.get('up', ''))
        if tar_code not in (0, 1):      # 1 = some files changed while packing (the server was running): fine
            subprocess.run(['rclone', 'deletefile', target + '/' + job['file']] + common, env=env, capture_output=True, timeout=300)
            return False, 0, 'The files could not be packed (%s).' % short(errors.get('tar', ''))

        # keep only the newest copies (only our own file names)
        try:
            out = subprocess.run(['rclone', 'lsjson', target, '--files-only'] + common, env=env, capture_output=True, text=True, timeout=300)
            names = sorted(item['Name'] for item in json.loads(out.stdout or '[]') if OURS.match(item.get('Name', '')))
            for name in names[:-max(1, int(job['keep']))]:
                subprocess.run(['rclone', 'deletefile', target + '/' + name] + common, env=env, capture_output=True, timeout=300)
                log('  removed the old copy %s' % name)
        except Exception as error:
            log('  could not tidy old copies: %s' % error)
        return True, sent[0], ''
    finally:
        shutil.rmtree(home, ignore_errors=True)


def main():
    global conf
    with open(CONF_FILE) as handle:
        conf = json.load(handle)
    if len(sys.argv) > 1 and sys.argv[1] == 'look':
        print('rclone:', shutil.which('rclone') or 'MISSING')
        print('servers live in:', volumes())
        print('panel answers:', 'yes' if panel('ping') is not None else 'no')
        return
    if not shutil.which('rclone'):
        log('rclone is missing: sudo apt-get install -y rclone')
    log('started: machine %s, panel %s, servers in %s' % (conf['node'], conf['panel'], volumes()))
    failed = False
    while True:
        try:
            job = panel('next').get('job')
            if failed:
                log('the panel answers again')
            failed = False
        except Exception as error:
            if not failed:
                log('the panel does not answer (%s)' % error)
            failed = True
            job = None
        if job:
            log('job %s: "%s" -> %s/%s' % (job['id'], job['name'], job['env'].get('RCLONE_CONFIG_DEST_TYPE'), job['file']))
            try:
                ok, size, note = run_job(job)
            except Exception as error:
                ok, size, note = False, 0, 'Something went wrong on our side (%s).' % type(error).__name__
            log('job %s: %s' % (job['id'], 'sent, %.1f MB' % (size / 1048576) if ok else 'failed: ' + note))
            tell(job['id'], ok, size, note)
            continue
        time.sleep(ASK_EVERY)


if __name__ == '__main__':
    main()
