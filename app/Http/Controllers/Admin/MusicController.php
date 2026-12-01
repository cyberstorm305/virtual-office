<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\OfficeSetting;
use App\Models\User;
use App\Support\JamLink;
use App\Support\Spotify;
use Illuminate\Http\Request;

class MusicController extends Controller
{
    public function show()
    {
        $row = OfficeSetting::row('music');

        return view('admin.music', [
            'music' => $row?->value, 'setBy' => $row?->updated_by ? User::find($row->updated_by) : null, 'setAt' => $row?->updated_at,
            'spotify' => Spotify::status(), 'spotifyConfigured' => Spotify::configured(), 'spotifyRedirect' => Spotify::redirectUri(),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'url' => ['required', 'string', 'max:300'],
            'label' => ['nullable', 'string', 'max:40'],
        ], ['url.required' => JamLink::MESSAGE, 'url.max' => JamLink::MESSAGE]);

        $url = JamLink::normalise($data['url']);
        if ($url === null) {
            return back()->withInput()->withErrors(['url' => JamLink::MESSAGE]);
        }

        OfficeSetting::put('music', ['url' => $url, 'label' => trim((string) ($data['label'] ?? ''))], $request->user());

        return redirect()->route('admin.music')->with('status', 'Office Jam saved.');
    }

    public function destroy(Request $request)
    {
        OfficeSetting::put('music', null, $request->user());

        return redirect()->route('admin.music')->with('status', 'Office Jam cleared.');
    }
}
