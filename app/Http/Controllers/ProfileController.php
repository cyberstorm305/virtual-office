<?php

namespace App\Http\Controllers;

use App\Http\Requests\RenameRequest;
use Illuminate\Http\Request;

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
}
