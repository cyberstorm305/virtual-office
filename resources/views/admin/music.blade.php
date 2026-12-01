@extends('layouts.app')

@section('title', 'Office music')
@section('heading', 'Office music')

@section('content')
    @if (session('status'))
        <section class="panel flash"><p class="hint" style="color:var(--text)">{{ session('status') }}</p></section>
    @endif

    <section class="panel">
        <h2>🎵 Office Jam</h2>
        <p class="hint" style="margin-bottom:14px">Spotify can't be shared across the office, so everyone listens in their own Spotify. Start a Jam, then paste its invite link here: Jam → Share → Copy link. The office shows it with a QR code.</p>
        <form method="POST" action="{{ route('admin.music.update') }}" class="invite">
            @csrf
            @method('PUT')
            <input type="text" name="url" value="{{ old('url', $music['url'] ?? '') }}" placeholder="https://open.spotify.com/socialsession/…" required maxlength="300" aria-label="Spotify Jam link" style="flex:1 1 320px;padding:10px 12px;font:inherit;font-size:.9rem;color:var(--text);background:var(--input-bg);border:1px solid var(--input-border);border-radius:10px">
            <input type="text" name="label" value="{{ old('label', $music['label'] ?? '') }}" placeholder="Label (optional)" maxlength="40" aria-label="Label" style="flex:0 1 200px;padding:10px 12px;font:inherit;font-size:.9rem;color:var(--text);background:var(--input-bg);border:1px solid var(--input-border);border-radius:10px">
            <button type="submit" class="btn">Save</button>
        </form>
        @error('url') <p class="error">{{ $message }}</p> @enderror
        @error('label') <p class="error">{{ $message }}</p> @enderror

        @if ($music)
            <p class="hint" style="margin-top:14px">Set @if ($setBy) by {{ $setBy->name }} @endif @if ($setAt) {{ $setAt->diffForHumans() }} @endif</p>
            <form method="POST" action="{{ route('admin.music.destroy') }}" style="margin-top:10px">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn ghost">Clear</button>
            </form>
        @else
            <p class="hint" style="margin-top:14px">No Jam is set.</p>
        @endif
    </section>

    <section class="panel" id="spotify">
        <h2>🎧 Now playing source</h2>
        <p class="hint" style="margin-bottom:14px">Connect the office DJ's Spotify account and the jukebox, the Jam dialog and the 2D view show what it's playing (title, artists, album art, progress). Read-only: the office can't control playback.</p>
        @if (session('spotify_error'))
            <p class="error">{{ session('spotify_error') }}</p>
        @endif

        @if (! $spotifyConfigured)
            <p class="hint">Spotify isn't set up on this server yet:</p>
            <ol class="hint" style="margin:8px 0 0 18px;line-height:1.6">
                <li>Create an app at developer.spotify.com (Dashboard → Create app, "Web API").</li>
                <li>Add this exact Redirect URI: <code>{{ $spotifyRedirect }}</code></li>
                <li>Add its Client ID and Client secret to <code>office.env</code> as <code>SPOTIFY_CLIENT_ID</code> and <code>SPOTIFY_CLIENT_SECRET</code>, then run <code>docker compose up -d</code> in the hub's folder so the app picks them up.</li>
            </ol>
            <p class="hint" style="margin-top:10px">Not using Docker? Put the two values in the app's <code>.env</code> instead, then run <code>php artisan config:cache</code>.</p>
        @elseif ($spotify && ! $spotify['needsReconnect'])
            <p class="hint" style="color:var(--text)">Connected as <strong>{{ $spotify['displayName'] }}</strong>
                @if ($spotify['connectedBy']) (by {{ $spotify['connectedBy'] }}@if ($spotify['connectedAt']), {{ $spotify['connectedAt']->diffForHumans() }}@endif)@endif</p>
            <form method="POST" action="{{ route('admin.music.spotify.destroy') }}" style="margin-top:10px">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn ghost">Disconnect</button>
            </form>
        @else
            @if ($spotify && $spotify['needsReconnect'])
                <p class="error">Spotify stopped accepting the connection for {{ $spotify['displayName'] }}. Reconnect Spotify.</p>
            @endif
            <a class="btn" href="{{ route('admin.music.spotify.connect') }}">{{ $spotify ? 'Reconnect Spotify' : 'Connect Spotify' }}</a>
            @if ($spotify)
                <form method="POST" action="{{ route('admin.music.spotify.destroy') }}" style="display:inline-block;margin-left:8px">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn ghost">Disconnect</button>
                </form>
            @endif
        @endif
        @if ($spotifyConfigured)
            <p class="hint" style="margin-top:14px">Redirect URI registered in the Spotify app: <code>{{ $spotifyRedirect }}</code></p>
        @endif
    </section>
@endsection
