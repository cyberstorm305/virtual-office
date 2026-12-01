@extends('layouts.auth')
@section('title', 'Set up two-factor')
@section('showIcon', '1')
@section('content')
    <h1>Set up <span class="hl">two-factor</span></h1>
    <p class="lead">Two-factor authentication is required before you can enter the office.</p>
    @if ($errors->any() && ! $errors->hasBag('confirmTwoFactorAuthentication'))<span class="error">{{ $errors->first() }}</span>@endif

    @if (! $enabled)
        <form method="POST" action="/user/two-factor-authentication">
            @csrf
            <button class="btn" type="submit">Start setup</button>
        </form>
    @else
        <p>1. Scan this QR code with an authenticator app (1Password, Authy, Google Authenticator).</p>
        <div class="qr">{!! $user->twoFactorQrCodeSvg() !!}</div>
        <p class="hint">Can't scan? Enter this key manually:</p>
        <p class="key">{{ Laravel\Fortify\Fortify::currentEncrypter()->decrypt($user->two_factor_secret) }}</p>

        <p>2. Save these recovery codes somewhere safe. Each works once if you lose your device.</p>
        <ul class="codes">
            @foreach ($user->recoveryCodes() as $code)<li>{{ $code }}</li>@endforeach
        </ul>

        <p>3. Enter the 6-digit code from the app to confirm.</p>
        <form method="POST" action="/user/confirmed-two-factor-authentication">
            @csrf
            <label>Authentication code
                <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]*" maxlength="6" required autofocus>
                @if ($errors->confirmTwoFactorAuthentication->has('code'))
                    <span class="error">{{ $errors->confirmTwoFactorAuthentication->first('code') }}</span>
                @endif
            </label>
            <button class="btn" type="submit">Confirm and continue</button>
        </form>
    @endif
@endsection
