<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SupervisorStockIdentity
{
    public function handle(Request $request, Closure $next): Response
    {
        $claims = $request->attributes->get('jwt_payload');
        if (! is_array($claims)) {
            return response()->json(['error' => 'Unauthorized.'], 401);
        }

        $azp = config('supervisor.stock_azp');
        $subject = config('supervisor.stock_subject');

        // Do not authorize assertions verified using Keycloak middleware's local development fallback.
        if (! env('KEYCLOAK_PUBLIC_KEY')
            || ! is_string($azp) || trim($azp) === '' || ($claims['azp'] ?? null) !== $azp
            || ! is_string($subject) || trim($subject) === '' || ($claims['sub'] ?? null) !== $subject
            || $request->attributes->get('user_roles') !== ['supervisor-stock-read']) {
            return response()->json(['error' => 'Forbidden.'], 403);
        }

        return $next($request);
    }
}
