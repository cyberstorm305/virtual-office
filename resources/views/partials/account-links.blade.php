{{-- The account half of the nav, shared by the settings-style pages and the office's account menu (same order everywhere). --}}
@php($navUser = auth()->user())
<a href="{{ route('settings.macs') }}" @if (request()->routeIs('settings.macs')) aria-current="page" @endif>My Macs</a>
<a href="{{ route('settings.profile') }}" @if (request()->routeIs('settings.profile')) aria-current="page" @endif>My profile</a>
<a href="{{ route('settings.avatar') }}" @if (request()->routeIs('settings.avatar')) aria-current="page" @endif>My avatar</a>
@if ($navUser->is_admin)
    <a href="{{ route('admin.people') }}" @if (request()->routeIs('admin.people')) aria-current="page" @endif>People</a>
    <a href="{{ route('admin.music') }}" @if (request()->routeIs('admin.music*')) aria-current="page" @endif>Office music</a>
    <a href="{{ route('admin.office') }}" @if (request()->routeIs('admin.office')) aria-current="page" @endif>Office settings</a>
@endif
<form method="POST" action="{{ route('logout') }}">@csrf<button type="submit">Log out</button></form>
