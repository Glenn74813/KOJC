// Public registration site: only what attendees need, open to everyone (no passcode). The events list (/), the
// registration and resend forms (/e/*), signed ticket links (/t/*) and static assets go to Laravel through the
// gateway Worker; anything else (login, dashboard, configuration) is sent to the admin site.

const PUBLIC = /^\/($|e\/|t\/|build\/|[^/]+\.(png|svg|ico|jpg|webp|txt|webmanifest)$)/;

export async function onRequest(context) {
  const { request, env } = context;
  const url = new URL(request.url);
  if (!PUBLIC.test(url.pathname)) {
    const admin = url.hostname.endsWith('.pages.dev') ? env.ADMIN_PAGES_HOST : env.ADMIN_HOST;
    return Response.redirect(`https://${admin}${url.pathname}${url.search}`, 302);
  }
  return env.GATEWAY.fetch(request);
}
