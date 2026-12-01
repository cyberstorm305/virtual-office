@extends('layouts.app')

@section('title', 'History')
@section('heading', 'Token history')

@php
    use App\Support\TokenFormat as T;

    $labels = ['7d' => '7 days', '30d' => '30 days', '90d' => '90 days', 'all' => 'All time'];
    $maxSeries = 8;
    $series = $rows->take($maxSeries)->values();
    $slotOf = $series->pluck('userId')->flip();          // userId => 0..7; the rest fold into "Others"
    $folded = $rows->count() > $maxSeries;
    $colorOf = fn ($userId) => $slotOf->has($userId) ? 'var(--series-'.($slotOf[$userId] + 1).')' : 'var(--series-other)';

    // Per-date stacks: [date => [[userId, total], ...]] in table order, folded users last.
    $byDate = [];
    foreach ($daily as $d) {
        $byDate[$d['date']][] = $d;
    }
    $dayTotals = [];
    foreach ($dates as $date) {
        $dayTotals[$date] = collect($byDate[$date] ?? [])->sum('total');
    }
    $max = max(1, ...array_values($dayTotals ?: [0]));
    // A "nice" axis top: 1, 2, 2.5 or 5 times a power of ten.
    $pow = 10 ** floor(log10($max));
    $axisTop = $pow;
    foreach ([1, 2, 2.5, 5, 10] as $m) { if ($m * $pow >= $max) { $axisTop = $m * $pow; break; } }

    $W = 720; $H = 250; $L = 64; $R = 8; $Tp = 18; $B = 34;
    $pw = $W - $L - $R; $ph = $H - $Tp - $B;
    $n = max(1, count($dates));
    $slot = $pw / $n;
    $gap = $slot > 6 ? 2 : ($slot > 2.5 ? 1 : 0);
    $bw = max(1, $slot - $gap);
    $orderIdx = fn ($uid) => $slotOf->has($uid) ? $slotOf[$uid] : 99;
    $fmtDay = fn ($d) => \Carbon\CarbonImmutable::parse($d)->format('j M');
    $nameOf = $rows->pluck('name', 'userId');

    // X-axis labels, counted back from the latest day: every day for 7 days, every week for 30/90 days,
    // and for "all" a multiple of a week that keeps it to about eight labels. On phones every other one
    // is hidden (class "alt") once there are more than six.
    $step = match ($range) { '7d' => 1, '30d', '90d' => 7, default => max(7, (int) ceil(count($dates) / 8 / 7) * 7) };
    $xTicks = [];
    for ($i = count($dates) - 1; $i >= 0; $i -= $step) {
        $xTicks[] = $i;
    }
    $xTicks = array_reverse($xTicks);
    $thin = count($xTicks) > 6;
    $tickAt = function (int $k) use ($xTicks, $L, $slot, $W, $R, $thin) {
        $i = $xTicks[$k];
        $x = $L + $i * $slot + $slot / 2;
        $anchor = 'middle';
        if ($x + 30 > $W - $R) { $x = $W - $R; $anchor = 'end'; }
        elseif ($x - 30 < $L) { $x = $L; $anchor = 'start'; }
        $alt = $thin && (count($xTicks) - 1 - $k) % 2 === 1;

        return [$i, round($x, 1), $anchor, $alt];
    };
@endphp

@section('content')
    <style>
        :root {
            --series-1: #257de0; --series-2: #f47230; --series-3: #00b894; --series-4: #f2a600;
            --series-5: #ee7fac; --series-6: #008a17; --series-7: #6a4ce2; --series-8: #ec4647; --series-other: #9ca3af;
            --grid: #e5e7eb;
        }
        @media (prefers-color-scheme: dark) {
            :root {
                --series-1: #338ced; --series-2: #e76624; --series-3: #00a888; --series-4: #d28e05;
                --series-5: #e24d8b; --series-6: #0aac23; --series-7: #9887ef; --series-8: #eb6263; --series-other: #6b7280;
                --grid: #14303d;
            }
        }
        .ranges { display: flex; flex-wrap: wrap; gap: 8px; margin: 0 0 16px; }
        .ranges a { padding: 7px 14px; border-radius: 999px; border: 1px solid var(--input-border); color: var(--muted); text-decoration: none; font-size: .85rem; font-weight: 600; }
        .ranges a:hover { color: var(--text); }
        .ranges a[aria-current=page] { background: var(--accent); border-color: var(--accent); color: var(--accent-text); }
        .ranges a:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
        table.list td.num, table.list th.num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        table.list tr.team td { font-weight: 700; border-bottom: 0; }
        .swatch { display: inline-block; width: 10px; height: 10px; border-radius: 3px; margin-right: 8px; vertical-align: baseline; }
        svg.chart { width: 100%; height: auto; display: block; }
        svg.chart text { fill: var(--muted); font-size: 11px; font-family: inherit; }
        /* The SVG scales down with its viewBox (about 0.45x at 390px), so phones get bigger text and fewer labels. */
        @media (max-width: 600px) { svg.chart text { font-size: 24px; } svg.chart text.alt { display: none; } }
        svg.chart .grid { stroke: var(--grid); stroke-width: 1; }
        svg.chart rect.seg { stroke: var(--panel); stroke-width: 1; }
        .legend { display: flex; flex-wrap: wrap; gap: 6px 16px; margin: 12px 0 0; padding: 0; list-style: none; font-size: .8rem; color: var(--text); }
        details.daily { margin-top: 14px; }
        details.daily summary { cursor: pointer; font-size: .85rem; color: var(--muted); }
        details.daily .table-wrap { max-height: 320px; overflow: auto; margin-top: 8px; }
    </style>

    <nav class="ranges" aria-label="Range">
        @foreach ($ranges as $r)
            <a href="{{ route('history', ['range' => $r]) }}" @if ($r === $range) aria-current="page" @endif>{{ $labels[$r] }}</a>
        @endforeach
    </nav>

    @if (! $hasAny)
        <section class="panel"><p class="hint">No history yet. It fills in as Macs report. Reinstall the helper to bring in the last month.</p></section>
    @else
        <section class="panel">
            <h2>Tokens per person</h2>
            @if ($rows->isEmpty())
                <p class="hint">No tokens in this range.</p>
            @else
                <div class="table-wrap">
                    <table class="list">
                        <thead><tr><th>Person</th><th class="num">{{ $labels[$range] }}</th>@if ($range !== 'all')<th class="num">All time</th>@endif</tr></thead>
                        <tbody>
                            @foreach ($rows as $r)
                                <tr title="input {{ T::short($r['input']) }} · output {{ T::short($r['output']) }} · cache read {{ T::short($r['cacheRead']) }} · cache creation {{ T::short($r['cacheCreation']) }}">
                                    <td><span class="swatch" style="background: {{ $colorOf($r['userId']) }}" aria-hidden="true"></span>{{ $r['name'] }}</td>
                                    <td class="num">{{ T::short($r['total']) }}</td>
                                    @if ($range !== 'all')<td class="num">{{ T::short($allTime[$r['userId']]['total'] ?? $r['total']) }}</td>@endif
                                </tr>
                            @endforeach
                            <tr class="team"><td>Team</td><td class="num">{{ T::short($teamRange) }}</td>@if ($range !== 'all')<td class="num">{{ T::short($teamAll) }}</td>@endif</tr>
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        @if ($rows->isNotEmpty())
        <section class="panel">
            <h2>Per day</h2>
            <svg class="chart" viewBox="0 0 {{ $W }} {{ $H }}" role="img" aria-label="Daily tokens per person, {{ $fmtDay($dates[0]) }} to {{ $fmtDay(end($dates)) }}. The numbers are in the table below the chart.">
                @foreach ([0, .5, 1] as $f)
                    @php $y = $Tp + $ph - $f * $ph; @endphp
                    <line class="grid" x1="{{ $L }}" x2="{{ $W - $R }}" y1="{{ round($y, 1) }}" y2="{{ round($y, 1) }}"></line>
                    <text x="{{ $L - 6 }}" y="{{ round($y + 4, 1) }}" text-anchor="end">{{ T::short($axisTop * $f) }}</text>
                @endforeach
                @foreach ($dates as $i => $date)
                    @php
                        $x = $L + $i * $slot + $gap / 2;
                        $stack = collect($byDate[$date] ?? [])->sortBy(fn ($d) => $orderIdx($d['userId']))->values();
                        $acc = 0;
                    @endphp
                    <g>
                        <title>{{ $fmtDay($date) }}: {{ T::short($dayTotals[$date]) }}@foreach ($stack as $s) · {{ $nameOf[$s['userId']] ?? 'Someone' }} {{ T::short($s['total']) }}@endforeach</title>
                        @foreach ($stack->where('total', '>', 0) as $s)
                            @php
                                $h = $s['total'] / $axisTop * $ph;
                                $acc += $h;
                            @endphp
                            <rect class="seg" x="{{ round($x, 2) }}" y="{{ round($Tp + $ph - $acc, 2) }}" width="{{ round($bw, 2) }}" height="{{ round($h, 2) }}" fill="{{ $colorOf($s['userId']) }}"></rect>
                        @endforeach
                    </g>
                @endforeach
                @foreach ($xTicks as $k => $_)
                    @php [$i, $x, $anchor, $alt] = $tickAt($k); @endphp
                    <text class="x{{ $alt ? ' alt' : '' }}" x="{{ $x }}" y="{{ $H - 8 }}" text-anchor="{{ $anchor }}">{{ $fmtDay($dates[$i]) }}</text>
                @endforeach
            </svg>
            <ul class="legend" aria-label="People">
                @foreach ($series as $r)
                    <li><span class="swatch" style="background: {{ $colorOf($r['userId']) }}" aria-hidden="true"></span>{{ $r['name'] }}</li>
                @endforeach
                @if ($folded)
                    <li><span class="swatch" style="background: var(--series-other)" aria-hidden="true"></span>Others</li>
                @endif
            </ul>
            <details class="daily">
                <summary>Daily numbers</summary>
                <div class="table-wrap">
                    <table class="list">
                        <thead><tr><th>Date</th><th class="num">Total</th><th>People</th></tr></thead>
                        <tbody>
                            @foreach (array_reverse($dates) as $date)
                                @if ($dayTotals[$date] > 0)
                                    <tr>
                                        <td>{{ $fmtDay($date) }}</td>
                                        <td class="num">{{ T::short($dayTotals[$date]) }}</td>
                                        <td>{{ collect($byDate[$date])->map(fn ($d) => ($nameOf[$d['userId']] ?? 'Someone').' '.T::short($d['total']))->implode(', ') }}</td>
                                    </tr>
                                @endif
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        </section>
        @endif
    @endif
@endsection
