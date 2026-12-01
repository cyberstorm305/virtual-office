<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTwoFactor
{
    /**
     * Only let users through once they have confirmed two-factor authentication.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Beta sign-ups confirm their email before anything else (invited people and existing
        // accounts are already verified).
        if ($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            if ($request->expectsJson()) {
                abort(403, 'Confirm your email address first.');
            }

            return redirect()->route('verification.notice');
        }

        if ($user === null || $user->two_factor_confirmed_at === null) {
            if ($request->expectsJson()) {
                abort(403, 'Two-factor authentication setup required.');
            }

            return redirect()->route('two-factor.setup');
        }

        return $next($request);
    }
}
