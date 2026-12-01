@extends('layouts.auth')
@section('title', 'Forgot password')
@section('content')
    <h1>Forgot <span class="hl">password</span></h1>
    @if (config('office.mail_enabled'))
        <p class="lead">We will email you a reset link.</p>
        @if (session('status'))<p class="status">{{ session('status') }}</p>@endif
        <form method="POST" action="/forgot-password">
            @csrf
            <label>Email
                <input type="email" name="email" value="{{ old('email') }}" autocomplete="username" required autofocus>
                @error('email')<span class="error">{{ $message }}</span>@enderror
            </label>
            <button class="btn" type="submit">Send reset link</button>
        </form>
    @else
        <p class="lead">{{ \App\Http\Middleware\PasswordResetNeedsMail::MESSAGE }}</p>
        <p class="hint" style="text-align:center">Admins make one from People &rarr; Reset link, then pass it on.</p>
    @endif
    <p class="center"><a class="link" href="/login">Back to sign in</a></p>
@endsection
