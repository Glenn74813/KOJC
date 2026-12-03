// Admin site (demo): everything staff use, behind a site passcode. Attendee pages live on the registration site
// (cloudflare/registration): the events list and the registration forms are sent there. Signed links (ticket
// pages, the "you're registered" page) are served here too, because their signature includes this address.
// Static assets stay public so the login page can load.
// The passcode matters because the demo accounts use a shared test password. DEMO_PASSCODE is a Pages secret set
// by cloudflare/deploy.sh; without it the site is open.

const PUBLIC = /^\/($|e\/|t\/|build\/|[^/]+\.(png|svg|ico|jpg|webp|txt|webmanifest)$)/;

export async function onRequest(context) {
  const { request, env } = context;
  const url = new URL(request.url);
  const passcode = (env.DEMO_PASSCODE || '').trim();
  const viaPagesDev = url.hostname.endsWith('.pages.dev');
  const registration = viaPagesDev ? env.REGISTRATION_PAGES_HOST : env.REGISTRATION_HOST;
  // The admin address opens the dashboard (sign in), not the attendees' events list.
  if (url.pathname === '/') {
    return Response.redirect(`${url.origin}/dashboard`, 302);
  }
  // Attendee pages belong on the registration site (unless signed for this address).
  if (registration && /^\/e\//.test(url.pathname) && !url.searchParams.has('signature')) {
    return Response.redirect(`https://${registration}${url.pathname}${url.search}`, 302);
  }
  if (passcode && !PUBLIC.test(url.pathname) && !(await authorized(request, passcode))) {
    return new Response('The KOJC EMS demo admin needs a passcode. Ask the person who shared this link.', {
      status: 401,
      headers: {
        'WWW-Authenticate': 'Basic realm="KOJC EMS demo", charset="UTF-8"',
        'content-type': 'text/plain; charset=utf-8',
        'cache-control': 'no-store',
      },
    });
  }
  return env.GATEWAY.fetch(request);
}

async function authorized(request, passcode) {
  const header = request.headers.get('Authorization') || '';
  if (!header.startsWith('Basic ')) return false;
  let decoded;
  try {
    decoded = atob(header.slice(6));
  } catch {
    return false;
  }
  return equal(decoded.slice(decoded.indexOf(':') + 1), passcode);
}

// Compares without returning early, so response time does not reveal the passcode.
async function equal(a, b) {
  const enc = new TextEncoder();
  const [ha, hb] = await Promise.all([crypto.subtle.digest('SHA-256', enc.encode(a)), crypto.subtle.digest('SHA-256', enc.encode(b))]);
  const x = new Uint8Array(ha);
  const y = new Uint8Array(hb);
  let diff = 0;
  for (let i = 0; i < x.length; i++) diff |= x[i] ^ y[i];
  return diff === 0;
}
