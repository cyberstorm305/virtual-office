<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class OfficePageController extends Controller
{
    public function show(Request $request): View|RedirectResponse
    {
        return $this->page($request, 'office');
    }

    public function show2d(Request $request): View|RedirectResponse
    {
        return $this->page($request, 'office-2d');
    }

    /** No Mac yet: off to connect, unless they chose "Just look around for now" (kept for the session). */
    private function page(Request $request, string $view): View|RedirectResponse
    {
        if ($request->query('look') === '1') {
            $request->session()->put('office.look', true);
        }
        if (! $request->session()->get('office.look') && ! $request->user()->devices()->exists()) {
            return redirect()->route('connect');
        }

        return view($view);
    }
}
