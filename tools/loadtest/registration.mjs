#!/usr/bin/env node
// Registration load test: many simulated attendees registering online at the same time.
//
//   node registration.mjs --base http://host:port --slug <event-slug> --count 3000 --concurrency 100 [--zones GA,LB] [--phone-start 0]
//
// Each virtual attendee opens the event page (session + CSRF cookie), then submits registrations through the same
// endpoint and payload as the public form. Reports throughput, response times and failures.
// Run it against a test copy: it creates real registrations. All traffic comes from one IP, so raise
// EMS_LIMIT_REGISTRATION_PER_IP on the server under test.
const arg = (k, d) => { const i = process.argv.indexOf(`--${k}`); return i > 0 ? process.argv[i + 1] : d; };
const BASE = arg('base'); const SLUG = arg('slug');
const COUNT = Number(arg('count', 1000)); const CONC = Number(arg('concurrency', 50));
const ZONES = (arg('zones', '') || '').split(',').filter(Boolean); const PHONE0 = Number(arg('phone-start', 0));
if (!BASE || !SLUG) { console.error('usage: --base URL --slug SLUG [--count N --concurrency C --zones GA,LB]'); process.exit(1); }

const cookieJar = () => {
  const jar = {};
  return {
    take(res) { for (const c of res.headers.getSetCookie?.() ?? []) { const [kv] = c.split(';'); const i = kv.indexOf('='); jar[kv.slice(0, i)] = kv.slice(i + 1); } },
    header() { return Object.entries(jar).map(([k, v]) => `${k}=${v}`).join('; '); },
    xsrf() { return decodeURIComponent(jar['XSRF-TOKEN'] ?? ''); },
  };
};

// Zone ids from the event page (Inertia page data).
const page = await fetch(`${BASE}/e/${SLUG}`).then((r) => r.text());
const data = JSON.parse(page.match(/data-page="([^"]+)"/)[1].replace(/&quot;/g, '"').replace(/&amp;/g, '&'));
const zones = data.props.zones.filter((z) => z.online && (ZONES.length === 0 || ZONES.includes(z.code)));
if (!zones.length) { console.error('no matching zone open online'); process.exit(1); }
console.log(`event ${data.props.event.name}: zones ${zones.map((z) => `${z.code} (${z.left} left)`).join(', ')}; ${COUNT} registrations, ${CONC} at a time`);

let next = 0; const lat = []; const outcome = { ok: 0, rejected: 0, error: 0 }; const statuses = {};
const t0 = Date.now();
async function attendee() {
  const jar = cookieJar();
  jar.take(await fetch(`${BASE}/e/${SLUG}`));
  for (;;) {
    const i = next++;
    if (i >= COUNT) return;
    const zone = zones[i % zones.length];
    const body = { seat_group_id: zone.id, leader: { first_name: 'Load', last_name: `Test ${i}`, phone: `0917${String(PHONE0 + i).padStart(7, '0')}`, email: '' }, members: [], consent: true, website: '' };
    const s = Date.now();
    try {
      const res = await fetch(`${BASE}/e/${SLUG}`, {
        method: 'POST', redirect: 'manual', body: JSON.stringify(body),
        headers: { 'Content-Type': 'application/json', Accept: 'text/html, application/xhtml+xml', 'X-Inertia': 'true', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': jar.xsrf(), Cookie: jar.header() },
      });
      jar.take(res);
      statuses[res.status] = (statuses[res.status] ?? 0) + 1;
      const loc = res.headers.get('location') ?? '';
      if (res.status >= 300 && res.status < 400 && loc.includes('/done/')) outcome.ok++;
      else if (res.status >= 300 && res.status < 500) outcome.rejected++;
      else outcome.error++;
    } catch { outcome.error++; statuses.network = (statuses.network ?? 0) + 1; }
    lat.push(Date.now() - s);
  }
}
await Promise.all(Array.from({ length: CONC }, attendee));
const secs = (Date.now() - t0) / 1000;
lat.sort((a, b) => a - b);
const p = (q) => lat[Math.min(lat.length - 1, Math.floor(q * lat.length))];
console.log(JSON.stringify({
  registrations: COUNT, concurrency: CONC, seconds: +secs.toFixed(1), per_minute: Math.round((outcome.ok / secs) * 60),
  ...outcome, statuses, ms: { p50: p(0.5), p90: p(0.9), p99: p(0.99), max: lat.at(-1) },
}));
