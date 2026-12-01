<?php

namespace App\Http\Controllers;

use App\Support\TokenHistory;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class LeaderboardController extends Controller
{
    public function show(Request $request)
    {
        if (! TokenHistory::leaderboardEnabled()) {
            return response()->view('errors.leaderboard-off', [], 404);
        }

        $today = TokenHistory::today($request->user()->workspace);
        $current = TokenHistory::weekStart($today);

        $monday = $current;
        $asked = $request->query('week');
        if (is_string($asked) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $asked)) {
            try {
                $date = CarbonImmutable::createFromFormat('!Y-m-d', $asked);
                $errors = CarbonImmutable::getLastErrors();
                if ($date !== false && empty($errors['warning_count']) && empty($errors['error_count'])) {
                    $monday = TokenHistory::weekStart($date);
                }
            } catch (\Throwable) {
                // fall back to the current week
            }
        }
        if ($monday->greaterThan($current)) {
            $monday = $current;
        }

        $isCurrent = $monday->equalTo($current);
        $label = $isCurrent
            ? 'This week ('.$monday->format('D j M').' – today)'
            : $monday->format('D j M').' – '.$monday->addDays(6)->format('D j M');

        return view('leaderboard', [
            'rows' => TokenHistory::week($monday->toDateString()),
            'label' => $label,
            'isCurrent' => $isCurrent,
            'prev' => $monday->subWeek()->toDateString(),
            'next' => $isCurrent ? null : $monday->addWeek()->toDateString(),
        ]);
    }
}
