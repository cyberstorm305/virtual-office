<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnsureTwoFactor;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** "/" is the office: visitors are sent to sign in, signed-in people pass the email + two-factor checks. */
class HomeController extends Controller
{
    public function __invoke(Request $request): Response
    {
        if (! Auth::check()) {
            return redirect()->guest(route('login'));
        }

        return app(EnsureTwoFactor::class)->handle(
            $request,
            fn (Request $request) => Router::toResponse($request, app(OfficePageController::class)->show($request)),
        );
    }
}
