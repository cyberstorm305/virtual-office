@extends('layouts.auth')
@section('title', 'Invitation')
@section('showIcon', '1')
@section('content')
    <h1>Invite <span class="hl">not valid</span></h1>
    <p class="lead">This invitation is invalid, expired or already used.</p>
    <p class="hint" style="text-align:center">Ask your admin for a new invite. If you've already joined, sign in instead.</p>
    <p class="center"><a class="btn" href="{{ route('login') }}" style="text-decoration:none">Sign in</a></p>
@endsection
