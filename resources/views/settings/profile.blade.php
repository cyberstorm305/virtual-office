@extends('layouts.app')

@section('title', 'My profile')
@section('heading', 'My profile')

@section('content')
    @if (session('status'))
        <section class="panel flash"><p class="hint" style="color:var(--text)">{{ session('status') }}</p></section>
    @endif

    <section class="panel">
        <form method="POST" action="{{ route('settings.profile.update') }}" class="invite">
            @csrf
            @method('PUT')
            <input type="text" name="name" value="{{ old('name', $user->name) }}" required maxlength="60" autocomplete="name" aria-label="Name">
            <button type="submit" class="btn">Save</button>
        </form>
        @error('name', 'rename') <p class="error">{{ $message }}</p> @enderror
        <p class="hint" style="margin:14px 0 0">This is the name your teammates see on the office floor. Email: <strong>{{ $user->email }}</strong> (not editable here).</p>
    </section>
@endsection
