<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applied to the web group (admin panel and Livewire). /dav and /health are
 * outside that group, so DAV responses keep the headers sabre sets.
 */
class SecurityHeaders
{
    private const POLICY = "frame-ancestors 'none'; object-src 'none'; base-uri 'self'; form-action 'self'";

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Frame-Options', 'DENY');
        // A policy the response set itself (the Files preview's sandbox) is kept.
        $policy = $response->headers->get('Content-Security-Policy');
        $response->headers->set('Content-Security-Policy', ($policy === null || $policy === '' ? '' : $policy.'; ').self::POLICY);
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        // No includeSubDomains: other services may share the domain.
        if (str_starts_with(strtolower((string) config('app.url')), 'https://')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }
}
