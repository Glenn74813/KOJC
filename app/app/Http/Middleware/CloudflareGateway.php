<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Online demo (cloudflare/README.md): requests that reach this PC through the Cloudflare quick tunnel
 * must carry the gateway Worker's key, so the tunnel address cannot be used to skip the site passcode.
 * Such requests always get the built assets, never the local Vite dev server (unreachable from the internet).
 */
class CloudflareGateway
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->headers->has('cf-ray') && ! $request->headers->has('cf-connecting-ip')) {
            return $next($request); // local or LAN request
        }
        $file = config('ems.cloudflare_gateway_key_file');
        $key = is_string($file) && is_readable($file) ? trim((string) file_get_contents($file)) : '';
        if ($key === '' || ! hash_equals($key, (string) $request->header('X-EMS-Gateway-Key'))) {
            return response('Not available through this address.', 403);
        }
        Vite::useHotFile(storage_path('framework/no-vite-hot-through-cloudflare'));

        return $next($request);
    }
}
