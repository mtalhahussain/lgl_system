<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()->requiresPasswordChange()
            && ! $request->routeIs('password.required', 'password.required.update', 'logout')) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Change your temporary password before continuing.',
                    'redirect' => route('password.required'),
                ], 403);
            }

            return redirect()->route('password.required');
        }

        return $next($request);
    }
}
