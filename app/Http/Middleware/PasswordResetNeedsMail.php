<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * With office mail off (the default), a reset email would only reach the log mailer. Say so plainly
 * instead of pretending a link is on its way: an admin hands out reset links from the People page.
 */
class PasswordResetNeedsMail
{
    public const MESSAGE = "Email isn't set up on this office. Ask an admin for a reset link.";

    public function handle(Request $request, Closure $next): Response
    {
        if (config('office.mail_enabled')) {
            return $next($request);
        }

        return $request->wantsJson()
            ? new JsonResponse(['message' => self::MESSAGE], 503)
            : back()->with('status', self::MESSAGE);
    }
}
