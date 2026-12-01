@extends('layouts.app')

@section('title', 'Office settings')
@section('heading', 'Office settings')

@section('content')
    @if (session('status'))
        <section class="panel flash"><p class="hint" style="color:var(--text)">{{ session('status') }}</p></section>
    @endif
    @if ($errors->any())
        <section class="panel flash err">@foreach ($errors->all() as $e)<p class="error">{{ $e }}</p>@endforeach</section>
    @endif

    <section class="panel">
        <h2>Office</h2>
        <form method="POST" action="{{ route('admin.office.update') }}" class="stack">
            @csrf @method('PUT')
            <label>Name<br><input type="text" name="name" value="{{ old('name', $workspace->name) }}" maxlength="80" required></label>
            <label>Timezone (when "Done today" starts)<br>
                <select name="timezone">
                    @foreach (timezone_identifiers_list() as $tz)
                        <option value="{{ $tz }}" @selected(old('timezone', $workspace->timezone) === $tz)>{{ $tz }}</option>
                    @endforeach
                </select>
            </label>
            <label><input type="hidden" name="shared_plan" value="0"><input type="checkbox" name="shared_plan" value="1" @checked(old('shared_plan', $workspace->shared_plan))>
                Everyone shares one Claude plan (show its usage once)</label>
            <label><input type="hidden" name="leaderboard" value="0"><input type="checkbox" name="leaderboard" value="1" @checked(old('leaderboard', $leaderboard))>
                Show token leaderboard</label>
            <div><button class="btn" type="submit">Save</button></div>
        </form>
    </section>

    <section class="panel">
        <h2>Teams</h2>
        <style>
            .teamrow input[type=text] { flex: 1 1 160px; }
            @media (max-width: 600px) { .teamrow > .hint { flex-basis: 100%; } }
        </style>
        <p class="hint" style="margin-bottom:8px">Teams colour people's name tags in the office. Useful when two companies or departments share one office.</p>
        @foreach ($teams as $team)
            <div class="row teamrow">
                <form method="POST" action="{{ route('admin.teams.update', $team) }}" class="invite" style="flex:1 1 320px">
                    @csrf @method('PATCH')
                    <span class="dot" style="background: {{ $team->accent }}; align-self:center"></span>
                    <input type="text" name="name" value="{{ $team->name }}" maxlength="60" required aria-label="Team name">
                    <select name="accent" aria-label="Colour">
                        @foreach ($accents as $c => $label)<option value="{{ $c }}" @selected($team->accent === $c)>{{ $label }}</option>@endforeach
                    </select>
                    <button class="btn ghost" type="submit">Save</button>
                </form>
                <span class="hint">{{ $team->users_count }} {{ \Illuminate\Support\Str::plural('person', $team->users_count) }}</span>
                @if ($team->users_count === 0 && $teams->count() > 1)
                    <form method="POST" action="{{ route('admin.teams.destroy', $team) }}">@csrf @method('DELETE')<button class="btn danger" type="submit">Remove</button></form>
                @endif
            </div>
        @endforeach
        <form method="POST" action="{{ route('admin.teams.store') }}" class="invite" style="margin-top:12px">
            @csrf
            <input type="text" name="name" placeholder="New team name" maxlength="60" required aria-label="New team name">
            <select name="accent" aria-label="Colour">@foreach ($accents as $c => $label)<option value="{{ $c }}">{{ $label }}</option>@endforeach</select>
            <button class="btn" type="submit">Add team</button>
        </form>
    </section>

    <section class="panel">
        <h2>People, teams and admins</h2>
        @foreach ($people as $person)
            <div class="row">
                <div class="who"><div class="name">{{ $person->name }}
                    @if ($person->id === $workspace->owner_id)<span class="badge on">Owner</span>@elseif ($person->is_admin)<span class="badge">Admin</span>@endif</div></div>
                <form method="POST" action="{{ route('admin.people.team', $person) }}" class="invite">
                    @csrf @method('PATCH')
                    <select name="company_id" aria-label="Team for {{ $person->name }}" onchange="this.form.submit()">
                        @foreach ($teams as $team)<option value="{{ $team->id }}" @selected($person->company_id === $team->id)>{{ $team->name }}</option>@endforeach
                    </select>
                </form>
                @if ($person->id !== $workspace->owner_id && ! $person->is(auth()->user()) && $person->adminRightsRemovableBy(auth()->user()))
                    <form method="POST" action="{{ route('admin.people.admin', $person) }}">
                        @csrf @method('PATCH')
                        <input type="hidden" name="admin" value="{{ $person->is_admin ? 0 : 1 }}">
                        <button class="btn ghost" type="submit">{{ $person->is_admin ? 'Remove admin' : 'Make admin' }}</button>
                    </form>
                @endif
            </div>
        @endforeach
    </section>

    @if ($isOwner)
        <section class="panel">
            <h2>Hand over ownership</h2>
            <p class="hint" style="margin-bottom:10px">The owner is always an admin and can hand the office over to someone else.</p>
            <form method="POST" action="{{ route('admin.office.transfer') }}" class="invite" onsubmit="return confirm('Hand over ownership of this office?')">
                @csrf
                <select name="user_id" aria-label="New owner">
                    @foreach ($people as $person)@if ($person->id !== $workspace->owner_id)<option value="{{ $person->id }}">{{ $person->name }}</option>@endif @endforeach
                </select>
                <button class="btn ghost" type="submit">Make owner</button>
            </form>
        </section>

    @endif
@endsection
