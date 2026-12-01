<?php

namespace App\Http\Controllers;

use App\Models\Invitation;
use App\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class InvitationController extends Controller
{
    public function show(string $token)
    {
        // A guest opening a link: the token, not a session, decides the workspace.
        $invitation = app(CurrentWorkspace::class)->acrossAll(
            fn () => Invitation::where('token_hash', Invitation::hashToken($token))->first(),
        );

        if (! $invitation?->isUsable() || User::where('email', $invitation->email)->exists()) {
            return $this->gone();
        }

        return view('auth.accept-invite', ['email' => $invitation->email]);
    }

    public function accept(Request $request, string $token)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ]);

        try {
            $user = DB::transaction(function () use ($token, $data) {
                $invitation = app(CurrentWorkspace::class)->acrossAll(
                    fn () => Invitation::where('token_hash', Invitation::hashToken($token))->lockForUpdate()->first(),
                );

                if (! $invitation?->isUsable() || User::where('email', $invitation->email)->exists()) {
                    return null;
                }

                $invitation->forceFill(['accepted_at' => now()])->save();

                // The new person joins the workspace that invited them.
                app(CurrentWorkspace::class)->set($invitation->workspace_id);

                $user = User::create([
                    'name' => $data['name'],
                    'email' => $invitation->email,
                    'password' => $data['password'],
                    'company_id' => $invitation->company_id,
                ]);
                // The invite link reached their inbox, so the address is confirmed.
                $user->forceFill(['email_verified_at' => now()])->save();

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->gone();
        }

        if (! $user) {
            return $this->gone();
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect('/user/two-factor-setup');
    }

    private function gone(): Response
    {
        return response('This invitation is invalid, expired or already used.', 410)
            ->header('Content-Type', 'text/plain; charset=UTF-8');
    }
}
