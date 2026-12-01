<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\NowPlaying;
use App\Support\Spotify;
use App\Support\SpotifyException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Connect / disconnect the Spotify account whose playback the office shows as "now playing". */
class SpotifyController extends Controller
{
    private const STATE = 'spotify_oauth_state';

    public function connect(Request $request): RedirectResponse
    {
        if (! Spotify::configured()) {
            return $this->back('Spotify isn’t set up yet: add SPOTIFY_CLIENT_ID and SPOTIFY_CLIENT_SECRET to the server’s .env first.');
        }
        $state = Str::random(40);
        $request->session()->put(self::STATE, $state);

        return redirect()->away(Spotify::authorizeUrl($state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $expected = $request->session()->pull(self::STATE);   // one-time: a replayed callback finds nothing
        $state = $request->query('state');
        if (! is_string($expected) || ! is_string($state) || ! hash_equals($expected, $state)) {
            return $this->back('That Spotify sign-in link expired or didn’t come from here. Press Connect Spotify again.');
        }
        if (! Spotify::configured()) {
            return $this->back('Spotify isn’t set up yet: add SPOTIFY_CLIENT_ID and SPOTIFY_CLIENT_SECRET to the server’s .env first.');
        }
        if ($request->query('error') !== null) {
            return $this->back('Spotify connection cancelled.');
        }
        $code = $request->query('code');
        if (! is_string($code) || $code === '' || strlen($code) > 2048) {
            return $this->back('Spotify didn’t send a sign-in code. Press Connect Spotify again.');
        }

        try {
            $name = Spotify::connect($code, $request->user());
        } catch (SpotifyException $e) {   // only our own safe messages; anything else is a normal 500
            Log::warning('Spotify connect failed: '.$e->getMessage());   // our own messages: status codes only

            return $this->back($e->getMessage());
        }
        NowPlaying::forget();

        return redirect()->route('admin.music')->with('status', "Spotify connected as {$name}.");
    }

    public function destroy(): RedirectResponse
    {
        Spotify::disconnect();
        NowPlaying::forget();

        return redirect()->route('admin.music')->with('status', 'Spotify disconnected.');
    }

    private function back(string $message): RedirectResponse
    {
        return redirect()->route('admin.music')->with('spotify_error', $message);
    }
}
