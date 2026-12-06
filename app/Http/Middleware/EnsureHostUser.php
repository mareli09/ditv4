<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Host-only pages (CMS, announcements, ML results, IT administration): partner-institution users are refused.
 * Partner coordinators and raters work only with their own institution's activities (CLAUDE.md §23.1).
 */
class EnsureHostUser
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->user()?->isPartner()) {
            abort(403);
        }

        return $next($request);
    }
}
