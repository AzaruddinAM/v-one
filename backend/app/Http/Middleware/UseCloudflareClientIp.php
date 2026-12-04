<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * When the site sits behind Cloudflare, the visitor's real address arrives in
 * the CF-Connecting-IP header, and every proxy on the way (Cloudflare, then
 * Hostinger's own front end) appends to X-Forwarded-For. Laravel trusts all
 * proxies here (bootstrap/app.php), so it reads the right-most forwarded
 * address, which could be a Cloudflare edge IP shared by many visitors. That
 * would make login and API rate limits hit innocent users together.
 *
 * This collapses X-Forwarded-For to the single address Cloudflare saw, so
 * $request->ip() is the visitor's own IP. Without Cloudflare the header is
 * absent and nothing changes.
 */
class UseCloudflareClientIp
{
    public function handle(Request $request, Closure $next): Response
    {
        $ip = trim((string) $request->headers->get('CF-Connecting-IP'));

        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
            $request->headers->set('X-Forwarded-For', $ip);
            $request->server->set('HTTP_X_FORWARDED_FOR', $ip);
        }

        return $next($request);
    }
}
