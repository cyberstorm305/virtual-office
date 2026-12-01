@extends('errors.layout')
@section('title', 'Leaderboard')
@section('heading', 'The leaderboard is turned off')
@section('message', 'An admin has switched the weekly token leaderboard off for this office. Your own numbers are still on the History page.')
@section('extra')<a class="link" href="{{ route('history') }}">Open History</a>@endsection
