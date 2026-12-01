<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\RenameRequest;
use App\Models\Company;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PeopleController extends Controller
{
    public function index()
    {
        return view('admin.people', [
            'companies' => Company::with(['users' => fn ($q) => $q->orderBy('name'), 'users.devices'])->orderBy('id')->get(),
            'invitations' => Invitation::with('company')->whereNull('accepted_at')->where('expires_at', '>', now())->orderBy('expires_at')->get(),
        ]);
    }

    public function invite(Request $request)
    {
        // Same form Invitation::issue stores, so "already has an account" matches on any database.
        if (is_string($request->input('email'))) {
            $request->merge(['email' => Str::lower(trim($request->input('email')))]);
        }

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255', Rule::unique(User::class, 'email')],
            'company_id' => ['required', Rule::exists(Company::class, 'id')->where('workspace_id', $request->user()->workspace_id)],
        ], [
            'email.unique' => 'That person already has an account.',
        ]);

        ['url' => $url] = Invitation::issue($data['email'], $request->user(), Company::findOrFail($data['company_id']));

        return redirect()->route('admin.people')->with('invite_url', $url);
    }

    /** Withdraw an invite that has not been used yet (sent to the wrong address, pasted in the wrong chat). */
    public function cancelInvite(Invitation $invitation)
    {
        if ($invitation->accepted_at !== null) {
            return $this->refuse('That invite has already been used.');
        }
        $invitation->delete();

        return redirect()->route('admin.people')->with('status', 'Cancelled the invite for '.$invitation->email.'.');
    }

    public function rename(RenameRequest $request, User $user)
    {
        $user->forceFill(['name' => $request->validated('name')])->save();

        return redirect()->route('admin.people')->with('status', 'Renamed to '.$user->name.'.');
    }

    public function destroy(Request $request, User $user)
    {
        if ($user->is($request->user())) {
            return $this->refuse('You cannot remove yourself.');
        }
        if ($user->workspace->owner_id === $user->id) {
            return $this->refuse('You cannot remove the office owner.');
        }
        if (! $user->adminRightsRemovableBy($request->user())) {
            return $this->refuse('Only the office owner can remove an admin.');
        }

        $removed = DB::transaction(function () use ($user) {
            // Lock the admin rows so two concurrent removals cannot leave zero admins.
            $admins = User::where('is_admin', true)->lockForUpdate()->pluck('id');

            if ($user->is_admin && $admins->count() <= 1) {
                return false;
            }

            $user->signOutEverywhere();
            // Their unused invites go with them: nobody is left to vouch for whoever opens the link.
            Invitation::where('invited_by', $user->id)->whereNull('accepted_at')->delete();
            // Through Eloquent so Device::deleting removes each device's tokens.
            $user->devices->each->delete();
            $user->delete();

            return true;
        });

        if (! $removed) {
            return $this->refuse('You cannot remove the last admin.');
        }

        return redirect()->route('admin.people')->with('status', 'Removed '.$user->name.'.');
    }

    public function resetLink(Request $request, User $user)
    {
        $this->authorizeReset($request->user(), $user);

        $token = Password::createToken($user);
        $user->signOutEverywhere();

        return redirect()->route('admin.people')->with(
            'reset_url',
            route('password.reset', ['token' => $token, 'email' => $user->email]),
        );
    }

    public function resetTwoFactor(Request $request, User $user)
    {
        $this->authorizeReset($request->user(), $user);

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
        $user->signOutEverywhere();

        return redirect()->route('admin.people')->with('status', 'Two-factor reset for '.$user->name.'.');
    }

    /** A refused action goes back to the people page with the reason, not to a bare error page. */
    private function refuse(string $message)
    {
        return redirect()->route('admin.people')->with('error', $message);
    }

    private function authorizeReset(User $actor, User $target): void
    {
        abort_unless($target->canBeResetBy($actor), 403, 'Only the office owner can reset an admin, and nobody can reset the owner here.');
    }
}
