<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Gzip large JSON responses (ticket downloads) when nginx is not in front. */
class GzipJson
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $content = $response->getContent();
        if ($content !== false && strlen($content) > 2048
            && str_contains((string) $request->header('Accept-Encoding'), 'gzip')
            && ! $response->headers->has('Content-Encoding')
            && function_exists('gzencode')) {
            $response->setContent(gzencode($content, 5));
            $response->headers->set('Content-Encoding', 'gzip');
            $response->headers->set('Vary', 'Accept-Encoding');
            $response->headers->remove('Content-Length');
        }

        return $response;
    }
}
