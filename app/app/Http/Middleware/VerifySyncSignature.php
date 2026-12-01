<?php

namespace App\Http\Middleware;

use App\Services\Sync\SyncBundle;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifySyncSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $ts = (string) $request->header('X-Sync-Timestamp');
        $sig = (string) $request->header('X-Sync-Signature');
        $bodySha = in_array($request->method(), ['GET', 'HEAD'], true) ? hash('sha256', '') : $this->bodyHash($request);
        if (! config('ems.sync.secret') || ! ctype_digit($ts) || abs(time() - (int) $ts) > 300
            || ! hash_equals(SyncBundle::signHash($request->method(), $request->getRequestUri(), $ts, $bodySha), $sig)) {
            return response()->json(['code' => 'SYNC_UNAUTHORIZED'], 401);
        }

        return $next($request);
    }

    /** Hashes the (possibly large) body as a stream. */
    private function bodyHash(Request $request): string
    {
        $ctx = hash_init('sha256');
        $stream = $request->getContent(true);
        while (! feof($stream)) {
            hash_update($ctx, (string) fread($stream, 1 << 20));
        }
        rewind($stream);

        return hash_final($ctx);
    }
}
