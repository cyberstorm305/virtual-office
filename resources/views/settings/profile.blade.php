@extends('layouts.app')

@section('title', 'My profile')
@section('heading', 'My profile')

@section('content')
    @if (session('status') === \Laravel\Fortify\Fortify::PASSWORD_UPDATED)
        <section class="panel flash"><p class="hint" style="color:var(--text)">Password changed.</p></section>
    @elseif (session('status'))
        <section class="panel flash"><p class="hint" style="color:var(--text)">{{ session('status') }}</p></section>
    @endif

    <section class="panel">
        <h2>Name</h2>
        <form method="POST" action="{{ route('settings.profile.update') }}" class="invite">
            @csrf
            @method('PUT')
            <input type="text" name="name" value="{{ old('name', $user->name) }}" required maxlength="60" autocomplete="name" aria-label="Name">
            <button type="submit" class="btn">Save</button>
        </form>
        @error('name', 'rename') <p class="error">{{ $message }}</p> @enderror
        <p class="hint" style="margin:14px 0 0">This is the name your teammates see on the office floor. Email: <strong>{{ $user->email }}</strong> (not editable here).</p>
    </section>

    <section class="panel">
        <h2>Change password</h2>
        <form method="POST" action="{{ route('user-password.update') }}" class="stack">
            @csrf
            @method('PUT')
            <label>Current password
                <input type="password" name="current_password" required autocomplete="current-password">
                @error('current_password', 'updatePassword') <span class="error">{{ $message }}</span> @enderror
            </label>
            <label>New password
                <input type="password" name="password" required minlength="12" autocomplete="new-password" aria-describedby="pw-hint">
                @error('password', 'updatePassword') <span class="error">{{ $message }}</span> @enderror
            </label>
            <label>New password again
                <input type="password" name="password_confirmation" required minlength="12" autocomplete="new-password">
            </label>
            <p class="hint" id="pw-hint">At least 12 characters.</p>
            <div><button type="submit" class="btn">Change password</button></div>
        </form>
    </section>

    <section class="panel" id="recovery">
        <h2>Recovery codes</h2>
        @isset($codes)
            <p class="hint" style="color:var(--text);margin-bottom:10px">{{ $codesAreNew ? 'New recovery codes. The old ones no longer work.' : 'Your recovery codes.' }} Each one signs you in once if you lose your authenticator. Keep them somewhere safe, like a password manager.</p>
            <ul class="codes">
                @foreach ($codes as $code)<li><code>{{ $code }}</code></li>@endforeach
            </ul>
        @else
            <p class="hint" style="margin-bottom:12px">Each code signs you in once if you lose your authenticator. Enter your password to see them, or to replace them with new ones.</p>
        @endisset
        <form method="POST" action="{{ route('settings.recovery-codes') }}" class="invite" id="codes-form">
            @csrf
            <input type="password" name="password" required autocomplete="current-password" aria-label="Your password" placeholder="Your password" style="padding:10px 12px;font:inherit;font-size:.9rem;color:var(--text);background:var(--input-bg);border:1px solid var(--input-border);border-radius:10px;flex:1 1 200px;min-width:0">
            <button type="submit" class="btn ghost">Show codes</button>
            <button type="submit" class="btn ghost" formaction="{{ route('settings.recovery-codes.regenerate') }}" onclick="return confirm('Make new recovery codes? The old ones stop working.')">New recovery codes</button>
        </form>
        @error('password', 'recoveryCodes') <p class="error">{{ $message }}</p> @enderror
    </section>
@endsection
