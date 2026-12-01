<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTwoFactorNotConfirmed
{
    /**
     * Refuse two-factor management once it has been confirmed; only an admin can reset it.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->two_factor_confirmed_at === null) {
            return $next($request);
        }

        $message = 'Two-factor is already set up. Ask an admin to reset it.';

        if ($request->expectsJson()) {
            abort(403, $message);
        }

        return redirect()->route('office')->with('status', $message);
    }
}
