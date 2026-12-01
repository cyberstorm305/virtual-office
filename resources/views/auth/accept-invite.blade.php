@extends('layouts.auth')
@section('title', 'Accept invitation')
@section('showIcon', '1')
@section('content')
    <h1>Join <span class="hl">{{ config('app.name') }}</span></h1>
    <p class="lead">Create your account to get started.</p>
    <form method="POST">
        @csrf
        <p>Email: <strong>{{ $email }}</strong></p>
        <label>Name
            <input type="text" name="name" value="{{ old('name') }}" maxlength="60" autocomplete="name" required>
            @error('name')<span class="error">{{ $message }}</span>@enderror
        </label>
        <label>Password
            <input type="password" name="password" minlength="12" autocomplete="new-password" required>
            @error('password')<span class="error">{{ $message }}</span>@enderror
        </label>
        <label>Confirm password
            <input type="password" name="password_confirmation" minlength="12" autocomplete="new-password" required>
        </label>
        <button class="btn" type="submit">Create account</button>
    </form>
@endsection
