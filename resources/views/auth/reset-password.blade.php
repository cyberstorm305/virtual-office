@extends('layouts.auth')
@section('title', 'Reset password')
@section('content')
    <h1>Reset <span class="hl">password</span></h1>
    <form method="POST" action="/reset-password">
        @csrf
        <input type="hidden" name="token" value="{{ $request->route('token') }}">
        <label>Email
            <input type="email" name="email" value="{{ old('email', $request->query('email')) }}" autocomplete="username" required>
            @error('email')<span class="error">{{ $message }}</span>@enderror
        </label>
        <label>New password
            <input type="password" name="password" minlength="12" autocomplete="new-password" required autofocus>
            @error('password')<span class="error">{{ $message }}</span>@enderror
        </label>
        <label>Confirm password
            <input type="password" name="password_confirmation" minlength="12" autocomplete="new-password" required>
        </label>
        <button class="btn" type="submit">Reset password</button>
    </form>
@endsection
