// Scanner site: the device API (/api/*) goes to Laravel on the host PC through the gateway Worker, so the PWA's
// own origin is its server URL. Phones authenticate with their device credential; no site passcode here.
export async function onRequest(context) {
  const url = new URL(context.request.url);
  if (url.pathname.startsWith('/api/')) {
    return context.env.GATEWAY.fetch(context.request);
  }
  return context.next();
}
