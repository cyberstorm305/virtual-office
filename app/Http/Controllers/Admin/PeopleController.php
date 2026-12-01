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

    public function rename(RenameRequest $request, User $user)
    {
        $user->forceFill(['name' => $request->validated('name')])->save();

        return redirect()->route('admin.people')->with('status', 'Renamed to '.$user->name.'.');
    }

    public function destroy(Request $request, User $user)
    {
        abort_if($user->is($request->user()), 422, 'You cannot remove yourself.');
        abort_if($user->workspace->owner_id === $user->id, 422, 'You cannot remove the office owner.');

        $removed = DB::transaction(function () use ($user) {
            // Lock the admin rows so two concurrent removals cannot leave zero admins.
            $admins = User::where('is_admin', true)->lockForUpdate()->pluck('id');

            if ($user->is_admin && $admins->count() <= 1) {
                return false;
            }

            $user->signOutEverywhere();
            // Through Eloquent so Device::deleting removes each device's tokens.
            $user->devices->each->delete();
            $user->delete();

            return true;
        });

        abort_unless($removed, 422, 'You cannot remove the last admin.');

        return redirect()->route('admin.people')->with('status', 'Removed '.$user->name.'.');
    }

    public function resetLink(User $user)
    {
        $token = Password::createToken($user);
        $user->signOutEverywhere();

        return redirect()->route('admin.people')->with(
            'reset_url',
            route('password.reset', ['token' => $token, 'email' => $user->email]),
        );
    }

    public function resetTwoFactor(User $user)
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
        $user->signOutEverywhere();

        return redirect()->route('admin.people')->with('status', 'Two-factor reset for '.$user->name.'.');
    }
}
