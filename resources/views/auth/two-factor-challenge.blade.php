@extends('layouts.auth')
@section('title', 'Two-factor check')
@section('showIcon', '1')
@section('content')
    <h1>Two-factor <span class="hl">check</span></h1>
    <p class="lead">Enter the 6-digit code from your authenticator app.</p>
    <form method="POST" action="/two-factor-challenge">
        @csrf
        <label>Authentication code
            <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]*" maxlength="6" autofocus>
            @error('code')<span class="error">{{ $message }}</span>@enderror
        </label>
        <button class="btn" type="submit">Continue</button>
    </form>
    <details>
        <summary>Use a recovery code instead</summary>
        <form method="POST" action="/two-factor-challenge" class="spaced">
            @csrf
            <label>Recovery code
                <input type="text" name="recovery_code" autocomplete="off">
                @error('recovery_code')<span class="error">{{ $message }}</span>@enderror
            </label>
            <button class="btn" type="submit">Use recovery code</button>
        </form>
    </details>
@endsection
