@extends('layouts.auth')
@section('title', 'Confirm your email')
@section('showIcon', '1')
@section('content')
    <h1>Check your <span class="hl">email</span></h1>
    <p class="lead">We sent a link to <strong>{{ auth()->user()->email }}</strong>. Open it on this device to confirm your address, then you'll set up two-factor sign-in.</p>
    @if (session('status') === 'verification-link-sent')
        <p class="status">A new link is on its way.</p>
    @endif
    <form method="POST" action="{{ route('verification.send') }}">
        @csrf
        <button class="btn" type="submit">Send the link again</button>
    </form>
    <form method="POST" action="{{ route('logout') }}">
        @csrf
        <p class="center"><button class="link" type="submit">Sign out</button></p>
    </form>
@endsection
