@extends('layouts.app')

@section('title', 'My Macs')
@section('heading', 'My Macs')

@section('content')
    @if (session('status'))
        <section class="panel flash"><p class="hint" style="color:var(--text)">{{ session('status') }}</p></section>
    @endif

    <section class="panel">
        @forelse ($devices as $device)
            <div class="row">
                <div class="who">
                    <div class="name">{{ $device->name }}</div>
                    <div class="email">{{ $device->last_seen_at ? 'last seen '.$device->last_seen_at->diffForHumans() : 'never seen' }}</div>
                </div>
                @if (\App\Support\Presence::isFresh($device))
                    <span class="badge on" data-online aria-label="online">online</span>
                @endif
                <form method="POST" action="{{ route('settings.macs.destroy', $device) }}" onsubmit="return confirm('Revoke this Mac? It will stop reporting.')">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn danger">Revoke</button>
                </form>
            </div>
        @empty
            <p class="hint">No Macs connected yet.</p>
        @endforelse
        <p style="margin:16px 0 0"><a class="btn" href="{{ route('connect') }}" style="text-decoration:none;display:inline-block">Connect another Mac</a></p>
        <p class="hint" style="margin:14px 0 0">To remove the Claude usage hook: on that Mac, run the command in <code>~/Library/Application Support/RivoOffice/UNDO-statusline.txt</code> in Terminal. It puts your own Claude Code status line back and leaves your other settings alone.</p>
    </section>
@endsection
