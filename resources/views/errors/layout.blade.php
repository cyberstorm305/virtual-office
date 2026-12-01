{{-- Every error page: the sign-in card layout (logo, dark mode) with one sentence and a way back. --}}
@extends('layouts.auth')
@section('showIcon', '1')
@section('content')
    <h1>@yield('heading')</h1>
    <p class="lead">@yield('message')</p>
    <p class="center"><a class="btn" href="{{ url('/') }}" style="text-decoration:none">Back to the office</a></p>
    @hasSection('extra')
        <p class="center">@yield('extra')</p>
    @endif
@endsection
