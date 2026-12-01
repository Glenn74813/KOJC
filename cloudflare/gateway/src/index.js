// KOJC EMS demo gateway Worker. The admin site hands it every request except its static fallback; the scanner
// site hands it /api/*. It forwards them to Laravel on the host PC through a Cloudflare quick tunnel, so each
// browser or phone only ever talks to its own https://*.pages.dev origin.
//
// BACKEND_ORIGIN (the tunnel address) and GATEWAY_KEY are secrets set by cloudflare/demo-backend.sh. The key goes
// to Laravel on every request; Laravel refuses requests that arrive through Cloudflare without it
// (App\Http\Middleware\CloudflareGateway), so the tunnel address cannot be used to skip the site passcode.

// Cloudflare returns these when the tunnel behind BACKEND_ORIGIN is gone or the PC is off.
const BACKEND_DOWN = new Set([502, 503, 504, 521, 522, 523, 524, 530]);
const DOWN = 'The KOJC EMS demo backend is not reachable. Is the host PC on and cloudflare/demo-backend.sh running?';

export default {
  async fetch(request, env) {
    const url = new URL(request.url);
    const origin = (env.BACKEND_ORIGIN || '').trim().replace(/\/+$/, '');
    if (!origin) {
      return down(request, 'The demo backend address is not set. Run cloudflare/demo-backend.sh on the host PC.');
    }

    const headers = new Headers(request.headers);
    const clientIp = request.headers.get('CF-Connecting-IP');
    if (clientIp) headers.set('X-Forwarded-For', clientIp);
    headers.set('X-Forwarded-Proto', 'https');
    headers.set('X-Forwarded-Host', url.host);
    headers.set('X-Forwarded-Port', '443');
    // The site passcode (Basic) is for Cloudflare only; device credentials (Bearer) must reach Laravel.
    if ((headers.get('Authorization') || '').startsWith('Basic ')) headers.delete('Authorization');
    if (env.GATEWAY_KEY) headers.set('X-EMS-Gateway-Key', env.GATEWAY_KEY);

    const hasBody = !['GET', 'HEAD'].includes(request.method);
    let response;
    try {
      response = await fetch(origin + url.pathname + url.search, {
        method: request.method,
        headers,
        body: hasBody ? request.body : undefined,
        redirect: 'manual',
      });
    } catch {
      return down(request, DOWN);
    }
    if (BACKEND_DOWN.has(response.status) && !response.headers.get('content-type')?.includes('json')) {
      return down(request, DOWN);
    }

    // Absolute redirects built with the tunnel's host are pointed back at the site.
    const location = response.headers.get('Location');
    if (location) {
      try {
        const target = new URL(location, origin);
        if (target.origin === new URL(origin).origin) {
          const rewritten = new Response(response.body, response);
          rewritten.headers.set('Location', `${url.origin}${target.pathname}${target.search}${target.hash}`);
          return rewritten;
        }
      } catch {
        // a malformed Location is passed on unchanged
      }
    }
    return response;
  },
};

function down(request, message) {
  const wantsJson = new URL(request.url).pathname.startsWith('/api/') || (request.headers.get('Accept') || '').includes('json');
  if (wantsJson) {
    // The scanner treats this like being offline and keeps scanning from its local data.
    return new Response(JSON.stringify({ code: 'BACKEND_UNREACHABLE', message }), {
      status: 503,
      headers: { 'content-type': 'application/json', 'cache-control': 'no-store' },
    });
  }
  return new Response(`<!doctype html><meta charset="utf-8"><title>KOJC EMS demo</title><p style="font:16px system-ui;margin:3rem">${message}</p>`, {
    status: 503,
    headers: { 'content-type': 'text/html; charset=utf-8', 'cache-control': 'no-store' },
  });
}
