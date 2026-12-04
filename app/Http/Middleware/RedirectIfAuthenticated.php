<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RedirectIfAuthenticated
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next, ...$guards): Response
    {
        if (auth()->check() && !auth()->user()->employmentEnded()) {
            return redirect()->route('admin.dashboard');
        }

        return $next($request);
    }
}
