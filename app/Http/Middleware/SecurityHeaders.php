<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * HTTPS only + baseline security headers (CLAUDE.md §23 A9, §16).
 * With security.force_https: plain-http requests are redirected (301) and HSTS is sent on https responses.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $forceHttps = (bool) config('security.force_https');
        if ($forceHttps && !$request->isSecure()) {
            return redirect()->secure($request->getRequestUri(), 301);
        }

        $response = $next($request);

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
        ];
        if ($forceHttps && $request->isSecure()) {
            $headers['Strict-Transport-Security'] = 'max-age=' . (int) config('security.hsts_max_age') . '; includeSubDomains';
        }
        foreach ($headers as $name => $value) {
            if (!$response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }
}
