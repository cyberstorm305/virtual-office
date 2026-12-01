<?php

namespace App\Http\Controllers;

use App\Http\Requests\RenameRequest;
use Illuminate\Http\Request;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;

class ProfileController extends Controller
{
    public function show(Request $request)
    {
        return view('settings.profile', ['user' => $request->user()]);
    }

    public function update(RenameRequest $request)
    {
        $request->user()->forceFill(['name' => $request->validated('name')])->save();

        return redirect()->route('settings.profile')->with('status', 'Saved.');
    }

    /**
     * Fortify's own recovery-code endpoints are locked once two-factor is confirmed (a stolen session must not
     * read them), so these ask for the password every time. The codes are rendered straight into the
     * response, never flashed into the session.
     */
    public function showRecoveryCodes(Request $request)
    {
        $this->confirmPassword($request);

        return view('settings.profile', ['user' => $request->user(), 'codes' => $request->user()->recoveryCodes(), 'codesAreNew' => false]);
    }

    public function regenerateRecoveryCodes(Request $request, GenerateNewRecoveryCodes $generate)
    {
        $this->confirmPassword($request);
        $generate($request->user());

        return view('settings.profile', ['user' => $request->user()->fresh(), 'codes' => $request->user()->fresh()->recoveryCodes(), 'codesAreNew' => true]);
    }

    private function confirmPassword(Request $request): void
    {
        $request->validateWithBag('recoveryCodes', [
            'password' => ['required', 'string', 'current_password:web'],
        ], [
            'password.current_password' => 'That password is not right.',
        ]);
    }
}
