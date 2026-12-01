@extends('layouts.app')

@section('title', 'People')
@section('heading', 'People')

@section('content')
    <style>.actions summary::-webkit-details-marker, .actions summary::marker { display: none; content: ''; }</style>
    @foreach (['invite_url' => 'Invite link (valid 7 days, single use)', 'reset_url' => 'Password reset link'] as $key => $label)
        @if (session($key))
            <section class="panel flash">
                <strong>{{ $label }}</strong>
                <div class="copy">
                    <input type="text" readonly value="{{ session($key) }}" id="flash-{{ $key }}" aria-label="{{ $label }}">
                    <button type="button" class="btn" data-copy="flash-{{ $key }}">Copy</button>
                </div>
            </section>
        @endif
    @endforeach

    @if (session('status'))
        <section class="panel flash"><p class="hint" style="color:var(--text)">{{ session('status') }}</p></section>
    @endif

    @if (session('error'))
        <section class="panel flash err" role="alert"><p class="error" style="margin:0">{{ session('error') }}</p></section>
    @endif

    @error('name', 'rename')
        <section class="panel flash"><p class="error">{{ $message }}</p></section>
    @enderror

    <section class="panel">
        <h2>Invite someone</h2>
        <form method="POST" action="{{ route('admin.invites.store') }}" class="invite">
            @csrf
            <input type="email" name="email" value="{{ old('email') }}" placeholder="name@example.com" required maxlength="255" aria-label="Email">
            <select name="company_id" aria-label="Team" required>
                @foreach ($companies as $company)
                    <option value="{{ $company->id }}" @selected(old('company_id') == $company->id)>{{ $company->name }}</option>
                @endforeach
            </select>
            <button type="submit" class="btn">Create invite</button>
        </form>
        @error('email') <p class="error">{{ $message }}</p> @enderror
        @error('company_id') <p class="error">{{ $message }}</p> @enderror
    </section>

    @if ($invitations->isNotEmpty())
        <section class="panel">
            <h2>Pending invites</h2>
            @foreach ($invitations as $invitation)
                <div class="row">
                    <div class="who">
                        <div class="name">{{ $invitation->email }}</div>
                        <div class="email">{{ $invitation->company?->name }} · expires {{ $invitation->expires_at->diffForHumans() }}</div>
                    </div>
                    <form method="POST" action="{{ route('admin.invites.destroy', $invitation) }}" onsubmit="return confirm('Cancel this invite? Its link will stop working.')">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn danger">Cancel invite</button>
                    </form>
                </div>
            @endforeach
        </section>
    @endif

    @foreach ($companies as $company)
        <section class="panel">
            <h2><span class="dot" style="background: {{ $company->accent }}"></span>{{ $company->name }}</h2>
            @forelse ($company->users as $person)
                <div class="row">
                    <div class="who">
                        <div class="name">{{ $person->name }}@if ($person->is_admin) <span class="badge">Admin</span>@endif</div>
                        <div class="email">{{ $person->email }}</div>
                    </div>
                    <span class="badge {{ $person->two_factor_confirmed_at ? 'on' : '' }}">2FA {{ $person->two_factor_confirmed_at ? 'on' : 'off' }}</span>
                    <div class="actions">
                        <details>
                            <summary class="btn ghost" style="cursor:pointer;list-style:none">Rename</summary>
                            <form method="POST" action="{{ route('admin.people.rename', $person) }}" class="invite">
                                @csrf
                                @method('PATCH')
                                <input type="text" name="name" value="{{ $person->name }}" required maxlength="60" aria-label="New name for {{ $person->name }}">
                                <button type="submit" class="btn">Save</button>
                            </form>
                        </details>
                        @if ($person->canBeResetBy(auth()->user()))
                            <form method="POST" action="{{ route('admin.people.reset-link', $person) }}">
                                @csrf
                                <button type="submit" class="btn ghost">Reset link</button>
                            </form>
                            @if ($person->two_factor_secret !== null)
                                <form method="POST" action="{{ route('admin.people.reset-2fa', $person) }}" onsubmit="return confirm('Reset two-factor for this person? They must set it up again.')">
                                    @csrf
                                    <button type="submit" class="btn ghost">Reset 2FA</button>
                                </form>
                            @endif
                        @endif
                        {{-- Nobody can remove themselves or the office owner, and only the owner can remove an admin. --}}
                        @if (! $person->is(auth()->user()) && $person->id !== auth()->user()->workspace?->owner_id && $person->adminRightsRemovableBy(auth()->user()))
                            <form method="POST" action="{{ route('admin.people.destroy', $person) }}" onsubmit="return confirm('Remove this person? This cannot be undone.')">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn danger">Remove</button>
                            </form>
                        @endif
                    </div>
                </div>
                @foreach ($person->devices as $device)
                    <div class="row" style="padding-left:16px">
                        <div class="who">
                            <div class="name">{{ $device->name }}</div>
                            <div class="email">Last seen {{ $device->last_seen_at ? $device->last_seen_at->diffForHumans() : 'never' }}</div>
                        </div>
                        <form method="POST" action="{{ route('admin.devices.destroy', $device) }}" onsubmit="return confirm('Revoke this device? Its helper will need to pair again.')">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn danger">Revoke</button>
                        </form>
                    </div>
                @endforeach
            @empty
                <p class="hint">No one here yet.</p>
            @endforelse
        </section>
    @endforeach

    <script>
        document.querySelectorAll('[data-copy]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var input = document.getElementById(btn.dataset.copy);
                input.select();
                var done = function () { btn.textContent = 'Copied'; };
                if (navigator.clipboard) { navigator.clipboard.writeText(input.value).then(done, function () { document.execCommand('copy'); done(); }); }
                else { document.execCommand('copy'); done(); }
            });
        });
    </script>
@endsection
