<?php

namespace App\Http\Controllers;

use App\Models\TokenDay;
use App\Support\TokenHistory;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class HistoryController extends Controller
{
    private const RANGES = ['7d' => 7, '30d' => 30, '90d' => 90, 'all' => null];

    private const CHART_CAP_DAYS = 365;

    public function show(Request $request)
    {
        $range = array_key_exists((string) $request->query('range'), self::RANGES) ? (string) $request->query('range') : '30d';
        $today = TokenHistory::today($request->user()->workspace);
        // Ingestion accepts dates up to today+1 (Macs ahead of the office timezone), so end at the latest stored date.
        $latest = TokenDay::max('date');
        $to = max($today->toDateString(), $latest ? substr((string) $latest, 0, 10) : '');

        $days = self::RANGES[$range];
        // Anchored on $to so a range is always exactly N dates, even when the latest stored date is tomorrow.
        $from = $days === null ? null : CarbonImmutable::parse($to)->subDays($days - 1)->toDateString();

        $rows = TokenHistory::totals($from, $days === null ? null : $to);
        $allTime = TokenHistory::totals(null, null)->keyBy('userId');

        $chartFrom = $from;
        if ($days === null) {
            $earliest = TokenDay::min('date');
            $chartFrom = $earliest ? CarbonImmutable::parse(substr((string) $earliest, 0, 10))->toDateString() : $to;
            $cap = CarbonImmutable::parse($to)->subDays(self::CHART_CAP_DAYS - 1)->toDateString();
            if ($chartFrom < $cap) {
                $chartFrom = $cap;
            }
        }

        $dates = [];
        for ($d = CarbonImmutable::parse($chartFrom); $d->toDateString() <= $to; $d = $d->addDay()) {
            $dates[] = $d->toDateString();
        }

        return view('history', [
            'range' => $range,
            'ranges' => array_keys(self::RANGES),
            'rows' => $rows,
            'allTime' => $allTime,
            'teamRange' => $rows->sum('total'),
            'teamAll' => $allTime->sum('total'),
            'dates' => $dates,
            'daily' => TokenHistory::daily($chartFrom, $to),
            'hasAny' => $allTime->isNotEmpty(),
        ]);
    }
}
