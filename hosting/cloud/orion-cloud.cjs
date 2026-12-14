#!/usr/bin/env node
// orion-cloud: makes, switches off, switches on and deletes the Orion panel's FREE VPS machines at
// Oracle. Runs on a small helper server as the user ubuntu, with the account key that is
// kept there (~/oci). The panel never gets an Oracle key: it only keeps a list of jobs, and this
// helper asks for them (hosting/backend/OrionHostingCloud.php).
//
//   node orion-cloud.cjs look        what the account has, and whether the panel answers (changes nothing)
//   node orion-cloud.cjs images      the Oracle picture each system would be made from (changes nothing)
//   node orion-cloud.cjs net-look    whether the walled-off network for the VPS exists (changes nothing)
//   node orion-cloud.cjs net-make    makes that network ONCE (free; asked for by the owner)
//   node orion-cloud.cjs run         the service: asks the panel for a job every 20 seconds
//   node orion-cloud.cjs gone N      waits until VPS N's machine and disk are fully gone (changes nothing)
//
// Settings: /etc/orion-cloud.json  { "panel": "https://...", "key": "...", "ociDir": "/home/ubuntu/oci",
//                                     "subnetId": "...", "maxVps": 1 }
//
// What it will never do, whatever the panel says:
//   - make anything but VM.Standard.E2.1.Micro (Oracle's always-free 1 GB machine)
//   - make one when the account already has 2 of those (the free number), when it already made
//     maxVps of its own, or when the account's disks plus the new one would pass the free 200 GB
//   - stop, start or delete a machine it did not make (marked with the tag orion-vps=yes and the
//     panel's VPS number); anything else is left alone
//   - put a machine anywhere but its own network "orion-vps-net", which has no way into the other
//     servers of the account
'use strict';

const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const https = require('https');
const http = require('http');
const net = require('net');

const CONF_FILE = process.env.ORION_CLOUD_CONF || '/etc/orion-cloud.json';
const conf = JSON.parse(fs.readFileSync(CONF_FILE, 'utf8'));
const oci = JSON.parse(fs.readFileSync(path.join(conf.ociDir || '/home/ubuntu/oci', 'oci.json'), 'utf8'));
const OCI_KEY = fs.readFileSync(path.resolve(conf.ociDir || '/home/ubuntu/oci', oci.keyFile), 'utf8');
const T = oci.tenancy;
const IAAS = `iaas.${oci.region}.oraclecloud.com`;
const IDENT = `identity.${oci.region}.oci.oraclecloud.com`;

const SHAPE = 'VM.Standard.E2.1.Micro';
const FREE_MICROS = 2;
const FREE_DISK_GB = 200;
const BOOT_GB = 50;
const MAX_VPS = Math.max(0, Math.min(2, Number(conf.maxVps ?? 1)));
const NET = { vcn: 'orion-vps-net', cidr: '10.50.0.0/16', subnet: 'orion-vps-subnet', subnetCidr: '10.50.1.0/24', gateway: 'orion-vps-gateway' };
const IN_TCP = [22, 80, 443, 25565];
const IN_UDP = [19132];
const OUT_TCP = [53, 80, 443];
const OUT_UDP = [53, 123];

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const log = (...a) => console.log(new Date().toISOString(), ...a);

// ------------------------------------------------------------------ Oracle calls (signed by hand)

function call(host, method, p, body) {
  return new Promise((resolve, reject) => {
    const headers = { date: new Date().toUTCString(), host };
    let names = ['(request-target)', 'date', 'host'];
    let payload = null;
    if (method === 'POST' || method === 'PUT') {
      payload = Buffer.from(body === undefined ? '' : JSON.stringify(body));
      headers['content-type'] = 'application/json';
      headers['content-length'] = String(payload.length);
      headers['x-content-sha256'] = crypto.createHash('sha256').update(payload).digest('base64');
      names = names.concat(['x-content-sha256', 'content-type', 'content-length']);
    }
    const signing = names.map((n) => (n === '(request-target)' ? `(request-target): ${method.toLowerCase()} ${p}` : `${n}: ${headers[n]}`)).join('\n');
    const sig = crypto.createSign('RSA-SHA256').update(signing).sign(OCI_KEY, 'base64');
    headers.authorization = `Signature version="1",keyId="${T}/${oci.user}/${oci.fingerprint}",algorithm="rsa-sha256",headers="${names.join(' ')}",signature="${sig}"`;
    const req = https.request({ host, method, path: p, headers, timeout: 60000 }, (res) => {
      let d = '';
      res.on('data', (c) => (d += c));
      res.on('end', () => {
        let data = null;
        try { data = d ? JSON.parse(d) : null; } catch { data = d; }
        resolve({ code: res.statusCode, data });
      });
    });
    req.on('timeout', () => req.destroy(new Error('Oracle did not answer in time')));
    req.on('error', reject);
    if (payload) req.write(payload);
    req.end();
  });
}

async function ok(host, method, p, body) {
  const r = await call(host, method, p, body);
  if (r.code >= 300) {
    const msg = r.data && r.data.message ? r.data.message : JSON.stringify(r.data).slice(0, 200);
    const e = new Error(`Oracle said ${r.code}: ${msg}`);
    e.code = r.code;
    throw e;
  }
  return r.data;
}

const q = (o) => Object.entries(o).map(([k, v]) => `${k}=${encodeURIComponent(v)}`).join('&');

async function listAll(host, p) {
  let out = [];
  let page = null;
  do {
    const r = await call(host, 'GET', p + (page ? `&page=${encodeURIComponent(page)}` : ''));
    if (r.code >= 300) throw new Error(`Oracle said ${r.code} listing ${p.split('?')[0]}`);
    out = out.concat(r.data || []);
    page = null; // the lists here are short; one page of 100 is plenty
  } while (page);
  return out;
}

const live = (x) => !['TERMINATED', 'TERMINATING'].includes(x.lifecycleState);

async function ads() {
  return (await ok(IDENT, 'GET', `/20160918/availabilityDomains?compartmentId=${T}`)).map((a) => a.name);
}

async function instances() {
  return (await listAll(IAAS, `/20160918/instances?compartmentId=${T}&limit=100`)).filter(live);
}

const mine = (i) => i.shape === SHAPE && i.freeformTags && i.freeformTags['orion-vps'] === 'yes';

async function diskUsed() {
  let gb = 0;
  for (const ad of await ads()) {
    for (const b of await listAll(IAAS, `/20160918/bootVolumes?compartmentId=${T}&availabilityDomain=${encodeURIComponent(ad)}&limit=100`)) {
      if (live(b)) gb += b.sizeInGBs;
    }
  }
  for (const v of await listAll(IAAS, `/20160918/volumes?compartmentId=${T}&limit=100`)) if (live(v)) gb += v.sizeInGBs;
  return gb;
}

async function publicIp(instanceId) {
  const att = (await ok(IAAS, 'GET', `/20160918/vnicAttachments?compartmentId=${T}&instanceId=${instanceId}`)).filter((a) => a.lifecycleState === 'ATTACHED');
  if (!att.length) return '';
  const vnic = await ok(IAAS, 'GET', `/20160918/vnics/${att[0].vnicId}`);
  return vnic.publicIp || '';
}

async function waitState(id, want, minutes) {
  const end = Date.now() + minutes * 60000;
  while (Date.now() < end) {
    const i = await ok(IAAS, 'GET', `/20160918/instances/${id}`);
    if (want.includes(i.lifecycleState)) return i.lifecycleState;
    if (i.lifecycleState === 'TERMINATED' && !want.includes('TERMINATED')) throw new Error('the machine was deleted while waiting');
    await sleep(15000);
  }
  throw new Error(`the machine did not reach ${want.join('/')} within ${minutes} minutes`);
}

function portOpen(host, port) {
  return new Promise((resolve) => {
    const s = net.connect({ host, port, timeout: 8000 });
    s.on('connect', () => { s.destroy(); resolve(true); });
    s.on('timeout', () => { s.destroy(); resolve(false); });
    s.on('error', () => resolve(false));
  });
}

async function subnet() {
  if (!conf.subnetId) throw new Error('the VPS network is not made yet (node orion-cloud.cjs net-make)');
  const s = await ok(IAAS, 'GET', `/20160918/subnets/${conf.subnetId}`);
  if (s.displayName !== NET.subnet || s.lifecycleState !== 'AVAILABLE') throw new Error('the subnet in the settings is not the VPS network');
  return s;
}

// ------------------------------------------------------------------ the jobs

// The systems the helper can make, the Oracle picture each comes from, and its login name.
// Keep in step with OrionHostingCloud::SYSTEMS in the panel.
const SYSTEMS = {
  'Ubuntu 24.04': { os: 'Canonical Ubuntu', version: '24.04', login: 'ubuntu', family: 'ubuntu' },
  'Ubuntu 26.04': { os: 'Canonical Ubuntu', version: '26.04', login: 'ubuntu', family: 'ubuntu' },
  'Ubuntu 22.04': { os: 'Canonical Ubuntu', version: '22.04', login: 'ubuntu', family: 'ubuntu' },
  'Oracle Linux 9': { os: 'Oracle Linux', version: '9', login: 'opc', family: 'oracle' },
};

function cloudConfig(vps, login, password, family) {
  if (!/^[A-Za-z0-9]{12,40}$/.test(password)) throw new Error('the panel sent no usable password');
  if (family === 'oracle') {
    // Oracle Linux: firewalld is on; fail2ban comes from EPEL and needs its ssh watch switched on
    const ports = IN_TCP.filter((p) => p !== 22).map((p) => `${p}/tcp`).concat(IN_UDP.map((p) => `${p}/udp`));
    return [
      '#cloud-config',
      `hostname: orion-vps-${vps}`,
      'ssh_pwauth: true',
      'chpasswd:',
      '  expire: false',
      '  users:',
      `    - {name: ${login}, password: "${password}", type: text}`,
      'write_files:',
      '  - path: /etc/fail2ban/jail.d/sshd.local',
      '    content: |',
      '      [sshd]',
      '      enabled = true',
      '      backend = systemd',
      'runcmd:',
      ...ports.map((p) => `  - firewall-cmd --permanent --add-port=${p}`),
      '  - firewall-cmd --reload',
      '  - dnf install -y -q oracle-epel-release-el9',
      '  - dnf install -y -q fail2ban fail2ban-systemd',
      '  - systemctl enable --now fail2ban',
      '',
    ].join('\n');
  }
  const rules = IN_TCP.filter((p) => p !== 22).map((p) => `  - iptables -I INPUT -p tcp -m state --state NEW --dport ${p} -j ACCEPT`)
    .concat(IN_UDP.map((p) => `  - iptables -I INPUT -p udp --dport ${p} -j ACCEPT`));
  return [
    '#cloud-config',
    `hostname: orion-vps-${vps}`,
    'ssh_pwauth: true',
    'chpasswd:',
    '  expire: false',
    '  users:',
    `    - {name: ${login}, password: "${password}", type: text}`,
    'runcmd:',
    ...rules,
    '  - netfilter-persistent save',
    '  - DEBIAN_FRONTEND=noninteractive apt-get update -q',
    '  - DEBIAN_FRONTEND=noninteractive apt-get install -y -q fail2ban',
    '  - systemctl enable --now fail2ban',
    '',
  ].join('\n');
}

async function findMine(vps) {
  const list = (await instances()).filter((i) => mine(i) && i.freeformTags['orion-vps-id'] === String(vps));
  if (list.length > 1) throw new Error(`more than one machine is marked for VPS ${vps}; look in the Oracle console`);
  return list[0] || null;
}

async function make(job) {
  const sys = SYSTEMS[job.os || 'Ubuntu 24.04'];
  if (!sys) throw new Error('the panel asked for a system the helper cannot make: ' + job.os);
  if (job.login !== sys.login) throw new Error('unexpected login name');
  let inst = await findMine(job.vps);
  if (!inst) {
    const sn = await subnet();
    const all = await instances();
    const micros = all.filter((i) => i.shape === SHAPE).length;
    if (micros >= FREE_MICROS) throw new Error(`the account already has ${micros} free small machines (the free number is ${FREE_MICROS})`);
    const ours = all.filter(mine).length;
    if (ours >= MAX_VPS) throw new Error(`the helper already made ${ours} VPS (its limit is ${MAX_VPS})`);
    const used = await diskUsed();
    if (used + BOOT_GB > FREE_DISK_GB) throw new Error(`not enough free disk: ${used} GB used, a new machine needs ${BOOT_GB} GB, the free total is ${FREE_DISK_GB} GB`);
    const images = await ok(IAAS, 'GET', `/20160918/images?${q({ compartmentId: T, operatingSystem: sys.os, operatingSystemVersion: sys.version, shape: SHAPE, sortBy: 'TIMECREATED', sortOrder: 'DESC', limit: 20 })}`);
    const image = images.find((i) => !/Minimal|GPU/i.test(i.displayName));
    if (!image) throw new Error(`no ${job.os || 'Ubuntu 24.04'} picture found at Oracle`);
    const ad = (await ads())[0];
    const body = {
      compartmentId: T,
      availabilityDomain: ad,
      shape: SHAPE,
      displayName: `orion-vps-${job.vps}`,
      sourceDetails: { sourceType: 'image', imageId: image.id, bootVolumeSizeInGBs: BOOT_GB },
      createVnicDetails: { subnetId: sn.id, assignPublicIp: true, displayName: `orion-vps-${job.vps}` },
      metadata: { user_data: Buffer.from(cloudConfig(job.vps, job.login, job.password, sys.family)).toString('base64') },
      freeformTags: { 'orion-vps': 'yes', 'orion-vps-id': String(job.vps) },
      instanceOptions: { areLegacyImdsEndpointsDisabled: true },
    };
    log(`making orion-vps-${job.vps} (${SHAPE}, ${BOOT_GB} GB, ${image.displayName}); disk used before: ${used} GB`);
    const r = await call(IAAS, 'POST', '/20160918/instances', body);
    if (r.code >= 300) {
      const msg = (r.data && r.data.message) || '';
      if (/capacity/i.test(msg)) throw new Error('Oracle has no room for a free small machine right now; try again later');
      if (r.code === 429) throw new Error('Oracle says too many requests right now; try again in a few minutes');
      throw new Error(`Oracle said ${r.code}: ${msg.slice(0, 160)}`);
    }
    inst = r.data;
  }
  await waitState(inst.id, ['RUNNING'], 15);
  let ip = '';
  for (let i = 0; i < 20 && !ip; i++) { ip = await publicIp(inst.id); if (!ip) await sleep(10000); }
  if (!ip) throw new Error('the machine has no public address');
  // wait for the login to answer, then a little longer for the password and the rest of the setup
  for (let i = 0; i < 30 && !(await portOpen(ip, 22)); i++) await sleep(10000);
  await sleep(90000);
  return ip;
}

// A delete counts as done only when the machine is gone AND its disk is gone, so the panel puts the
// place back into stock only then (the free disk is really free again).
async function waitGone(vps, instanceId) {
  const end = Date.now() + 20 * 60000;
  const disk = `orion-vps-${vps} (Boot Volume)`;
  for (;;) {
    let machine = false;
    if (instanceId) {
      const r = await call(IAAS, 'GET', `/20160918/instances/${instanceId}`);
      machine = r.code === 200 && r.data.lifecycleState !== 'TERMINATED';
    }
    let disks = 0;
    for (const ad of await ads()) {
      disks += (await listAll(IAAS, `/20160918/bootVolumes?compartmentId=${T}&availabilityDomain=${encodeURIComponent(ad)}&limit=100`))
        .filter((b) => b.displayName === disk && b.lifecycleState !== 'TERMINATED').length;
    }
    if (!machine && disks === 0) return;
    if (Date.now() > end) throw new Error(`still not fully gone after 20 minutes (machine ${machine ? 'still there' : 'gone'}, disk ${disks ? 'still there' : 'gone'}); look in the Oracle console`);
    await sleep(15000);
  }
}

async function act(job, action) {
  const inst = await findMine(job.vps);
  if (action === 'delete') {
    if (inst) {
      log(`deleting ${inst.displayName} with its disk`);
      await ok(IAAS, 'DELETE', `/20160918/instances/${inst.id}?preserveBootVolume=false`);
    }
    await waitGone(job.vps, inst ? inst.id : null);
    log(`orion-vps-${job.vps}: machine and disk are fully gone`);
    return '';
  }
  if (!inst) throw new Error('no machine made by the helper was found for this VPS');
  const want = action === 'stop' ? 'STOPPED' : 'RUNNING';
  if (inst.lifecycleState !== want) {
    log(`${action} ${inst.displayName}`);
    await ok(IAAS, 'POST', `/20160918/instances/${inst.id}?action=${action === 'stop' ? 'SOFTSTOP' : 'START'}`);
    await waitState(inst.id, [want], 10);
  }
  return action === 'start' ? await publicIp(inst.id) : '';
}

// ------------------------------------------------------------------ the panel

function panel(what, query) {
  return new Promise((resolve, reject) => {
    const u = new URL(`${conf.panel.replace(/\/$/, '')}/orion-hosting/cloud/${what}${query ? '?' + q(query) : ''}`);
    const mod = u.protocol === 'http:' ? http : https;
    const req = mod.request(u, { method: 'GET', headers: { authorization: `Bearer ${conf.key}`, accept: 'application/json', 'user-agent': 'orion-cloud' }, timeout: 30000 }, (res) => {
      let d = '';
      res.on('data', (c) => (d += c));
      res.on('end', () => {
        if (res.statusCode !== 200) return reject(new Error(`panel answered ${res.statusCode}`));
        try { resolve(JSON.parse(d)); } catch { reject(new Error('panel answer was not readable')); }
      });
    });
    req.on('timeout', () => req.destroy(new Error('panel did not answer in time')));
    req.on('error', reject);
    req.end();
  });
}

async function runOnce() {
  const { job } = await panel('next');
  if (!job) return false;
  log(`job ${job.id}: ${job.action} VPS ${job.vps}`);
  let result = { job: job.id, ok: 1, address: '', note: '' };
  try {
    if (job.action === 'make') result.address = await make(job);
    else if (['stop', 'start', 'delete'].includes(job.action)) result.address = await act(job, job.action);
    else throw new Error('unknown job');
  } catch (e) {
    log(`job ${job.id} failed: ${e.message}`);
    result = { job: job.id, ok: 0, address: '', note: String(e.message).slice(0, 170) };
  }
  for (let i = 0; i < 10; i++) {
    try { await panel('done', result); break; } catch (e) { log(`could not tell the panel (${e.message}), trying again`); await sleep(30000); }
  }
  log(`job ${job.id} ${result.ok ? 'done' + (result.address ? ' at ' + result.address : '') : 'failed'}`);
  return true;
}

async function run() {
  log(`started; limit ${MAX_VPS} VPS, panel ${conf.panel}`);
  for (;;) {
    let busy = false;
    try { busy = await runOnce(); } catch (e) { log(`panel: ${e.message}`); }
    await sleep(busy ? 3000 : 20000);
  }
}

// ------------------------------------------------------------------ the network (made once)

async function findNet() {
  const vcn = (await listAll(IAAS, `/20160918/vcns?compartmentId=${T}&limit=100`)).find((v) => v.displayName === NET.vcn && live(v)) || null;
  let sn = null;
  let gw = null;
  if (vcn) {
    sn = (await listAll(IAAS, `/20160918/subnets?compartmentId=${T}&vcnId=${vcn.id}&limit=100`)).find((s) => s.displayName === NET.subnet && live(s)) || null;
    gw = (await listAll(IAAS, `/20160918/internetGateways?compartmentId=${T}&vcnId=${vcn.id}&limit=100`)).find((g) => g.displayName === NET.gateway && live(g)) || null;
  }
  return { vcn, sn, gw };
}

function rules() {
  const any = '0.0.0.0/0';
  const ingress = IN_TCP.map((p) => ({ protocol: '6', source: any, isStateless: false, tcpOptions: { destinationPortRange: { min: p, max: p } } }))
    .concat(IN_UDP.map((p) => ({ protocol: '17', source: any, isStateless: false, udpOptions: { destinationPortRange: { min: p, max: p } } })))
    .concat([{ protocol: '1', source: any, isStateless: false, icmpOptions: { type: 3, code: 4 } }, { protocol: '1', source: NET.cidr, isStateless: false, icmpOptions: { type: 3 } }]);
  const egress = OUT_TCP.map((p) => ({ protocol: '6', destination: any, isStateless: false, tcpOptions: { destinationPortRange: { min: p, max: p } } }))
    .concat(OUT_UDP.map((p) => ({ protocol: '17', destination: any, isStateless: false, udpOptions: { destinationPortRange: { min: p, max: p } } })));
  return { ingressSecurityRules: ingress, egressSecurityRules: egress };
}

async function netMake() {
  let { vcn, sn, gw } = await findNet();
  if (!vcn) {
    log(`making network ${NET.vcn} ${NET.cidr}`);
    vcn = await ok(IAAS, 'POST', '/20160918/vcns', { compartmentId: T, cidrBlocks: [NET.cidr], displayName: NET.vcn });
    for (let i = 0; i < 20 && vcn.lifecycleState !== 'AVAILABLE'; i++) { await sleep(5000); vcn = await ok(IAAS, 'GET', `/20160918/vcns/${vcn.id}`); }
  }
  if (!gw) {
    log('making its internet gateway');
    gw = await ok(IAAS, 'POST', '/20160918/internetGateways', { compartmentId: T, vcnId: vcn.id, isEnabled: true, displayName: NET.gateway });
    for (let i = 0; i < 20 && gw.lifecycleState !== 'AVAILABLE'; i++) { await sleep(5000); gw = await ok(IAAS, 'GET', `/20160918/internetGateways/${gw.id}`); }
  }
  log('setting its route and firewall rules');
  await ok(IAAS, 'PUT', `/20160918/routeTables/${vcn.defaultRouteTableId}`, { routeRules: [{ destination: '0.0.0.0/0', destinationType: 'CIDR_BLOCK', networkEntityId: gw.id }] });
  await ok(IAAS, 'PUT', `/20160918/securityLists/${vcn.defaultSecurityListId}`, rules());
  if (!sn) {
    log(`making subnet ${NET.subnet} ${NET.subnetCidr}`);
    sn = await ok(IAAS, 'POST', '/20160918/subnets', {
      compartmentId: T, vcnId: vcn.id, cidrBlock: NET.subnetCidr, displayName: NET.subnet, prohibitPublicIpOnVnic: false,
      routeTableId: vcn.defaultRouteTableId, securityListIds: [vcn.defaultSecurityListId],
    });
    for (let i = 0; i < 20 && sn.lifecycleState !== 'AVAILABLE'; i++) { await sleep(5000); sn = await ok(IAAS, 'GET', `/20160918/subnets/${sn.id}`); }
  }
  console.log(`subnet ${sn.id} ${sn.lifecycleState}`);
  return sn.id;
}

async function look() {
  const all = await instances();
  const used = await diskUsed();
  const { vcn, sn } = await findNet();
  console.log(`servers: ${all.map((i) => `${i.displayName} (${i.shape}, ${i.lifecycleState})`).join(', ') || 'none'}`);
  console.log(`free small machines used: ${all.filter((i) => i.shape === SHAPE).length} of ${FREE_MICROS}`);
  console.log(`VPS made by the helper: ${all.filter(mine).length} (its limit: ${MAX_VPS})`);
  console.log(`disk used: ${used} GB of the free ${FREE_DISK_GB} GB (a VPS needs ${BOOT_GB} GB)`);
  console.log(`VPS network: ${vcn ? 'yes' : 'NOT MADE'}${sn ? ', subnet ' + (sn.id === conf.subnetId ? 'in the settings' : 'NOT in the settings') : ''}`);
  try { await panel('ping'); console.log('panel answers: yes'); } catch (e) { console.log(`panel answers: NO (${e.message})`); }
}

const cmd = process.argv[2];
const images = async () => { for (const [name, s] of Object.entries(SYSTEMS)) { const list = await ok(IAAS, 'GET', `/20160918/images?${q({ compartmentId: T, operatingSystem: s.os, operatingSystemVersion: s.version, shape: SHAPE, sortBy: 'TIMECREATED', sortOrder: 'DESC', limit: 20 })}`); const i = list.find((x) => !/Minimal|GPU/i.test(x.displayName)); console.log(`${name}: ${i ? i.displayName : 'NONE'}`); } };
const main = { look, run, images, gone: async () => { await waitGone(String(Number(process.argv[3])), null); console.log(`orion-vps-${Number(process.argv[3])}: machine and disk are fully gone`); }, 'net-look': async () => { const n = await findNet(); console.log(JSON.stringify({ vcn: !!n.vcn, subnet: n.sn ? n.sn.id : null, gateway: !!n.gw })); }, 'net-make': netMake }[cmd];
if (!main) {
  console.log('use: look | images | net-look | net-make | run');
  process.exit(1);
}
main().catch((e) => { console.error(`failed: ${e.message}`); process.exit(1); });
