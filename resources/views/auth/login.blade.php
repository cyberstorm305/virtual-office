@extends('layouts.auth')
@section('title', 'Sign in')
@section('showIcon', '1')
@section('content')
    <h1>Welcome <span class="hl">back</span></h1>
    <p class="lead">Sign in to your office.</p>
    @if (session('status'))<p class="status">{{ session('status') }}</p>@endif
    <form method="POST" action="/login">
        @csrf
        <label>Email
            <input type="email" name="email" value="{{ old('email') }}" autocomplete="username" required autofocus>
            @error('email')<span class="error">{{ $message }}</span>@enderror
        </label>
        <label>Password
            <input type="password" name="password" autocomplete="current-password" required>
        </label>
        <button class="btn" type="submit">Sign in</button>
    </form>
    <p class="center"><a class="link" href="/forgot-password">{{ config('office.mail_enabled') ? 'Forgot password?' : 'Forgot password? Ask an admin for a reset link' }}</a></p>
@endsection
