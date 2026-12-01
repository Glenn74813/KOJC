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
        $body = in_array($request->method(), ['GET', 'HEAD'], true) ? '' : $request->getContent();
        if (! config('ems.sync.secret') || ! ctype_digit($ts) || abs(time() - (int) $ts) > 300
            || ! hash_equals(SyncBundle::sign($request->method(), $request->getRequestUri(), $ts, $body), $sig)) {
            return response()->json(['code' => 'SYNC_UNAUTHORIZED'], 401);
        }

        return $next($request);
    }
}
