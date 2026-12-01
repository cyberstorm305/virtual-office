@extends('layouts.app')

@section('title', 'Leaderboard')
@section('heading', 'Weekly leaderboard')

@php use App\Support\TokenFormat as T; @endphp

@section('content')
    <style>
        .weeknav { display: flex; align-items: center; gap: 12px; margin: 0 0 16px; font-weight: 600; }
        .weeknav a { padding: 4px 12px; border-radius: 999px; border: 1px solid var(--input-border); color: var(--muted); text-decoration: none; font-size: 1.1rem; line-height: 1.4; }
        .weeknav a:hover { color: var(--text); }
        .weeknav a:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
        .weeknav .spacer { display: inline-block; width: 40px; }
        table.list td.num, table.list th.num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        table.list td.rank { width: 2.5em; color: var(--muted); font-variant-numeric: tabular-nums; }
    </style>

    <nav class="weeknav" aria-label="Week">
        <a href="{{ route('leaderboard', ['week' => $prev]) }}" aria-label="Previous week">‹</a>
        <span>{{ $label }}</span>
        @if ($next)
            <a href="{{ route('leaderboard', ['week' => $next]) }}" aria-label="Next week">›</a>
        @else
            <span class="spacer" aria-hidden="true"></span>
        @endif
    </nav>

    <section class="panel">
        @if ($rows->isEmpty())
            <p class="hint">{{ $isCurrent ? 'No tokens yet this week.' : 'No tokens that week.' }}</p>
        @else
            <div class="table-wrap">
                <table class="list">
                    <thead><tr><th>#</th><th>Person</th><th class="num">Tokens</th><th class="num">Share</th></tr></thead>
                    <tbody>
                        @foreach ($rows as $i => $r)
                            <tr>
                                <td class="rank">{{ $i + 1 }}.</td>
                                <td>{{ $r['name'] }}</td>
                                <td class="num">{{ T::short($r['total']) }}</td>
                                <td class="num">{{ round($r['share'] * 100) }}%</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endsection
