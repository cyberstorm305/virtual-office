<?php

namespace App\Support;

use App\Models\Device;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Claude usage reported by the helper (per device): tokens used today on that Mac and, for
 * claude.ai Pro/Max plans, the plan usage % seen by the status-line hook.
 *
 * clean() is lenient by design: anything malformed makes it return null so the report itself is
 * never refused; numbers in range are clamped. The feed sums today's tokens per person (and for
 * the whole office) and picks the most recently observed plan.
 */
class DeviceUsage
{
    public const MAX_TOKENS = 1_000_000_000_000;

    /** A device's usage counts for the feed only if it was reported within this many hours. */
    public const FRESH_HOURS = 26;

    /** A plan reading older than this many hours is ignored. */
    public const PLAN_MAX_AGE_HOURS = 12;

    private const TOKEN_FIELDS = ['input', 'output', 'cacheRead', 'cacheCreation'];

    private const MIN_EPOCH = 1_000_000_000;

    private const MAX_EPOCH = 4_102_444_800;

    /**
     * The usage object to store, or null when it is missing or malformed (then it is ignored).
     *
     * @return array{tokensToday: array<string, int|string>|null, plan: array<string, int|float|null>|null}|null
     */
    public static function clean(mixed $raw): ?array
    {
        if (! is_array($raw) || array_is_list($raw)) {   // [] (or {} decoded) counts as "no usage" too
            return null;
        }
        $tokens = $raw['tokensToday'] ?? null;
        $plan = $raw['plan'] ?? null;
        if (($tokens !== null && ! is_array($tokens)) || ($plan !== null && ! is_array($plan))) {
            return null;
        }

        $cleanTokens = null;
        if ($tokens !== null) {
            $date = $tokens['date'] ?? null;
            if (! is_string($date) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return null;
            }
            $cleanTokens = [];
            foreach (self::TOKEN_FIELDS as $field) {
                $v = $tokens[$field] ?? null;
                if (! self::isNumber($v)) {
                    return null;
                }
                $cleanTokens[$field] = (int) min(max($v, 0), self::MAX_TOKENS);
            }
            $cleanTokens['date'] = $date;
        }

        $cleanPlan = null;
        if ($plan !== null) {
            $observed = $plan['observedAt'] ?? null;
            if (! self::isNumber($observed) || $observed < self::MIN_EPOCH || $observed > self::MAX_EPOCH) {
                return null;
            }
            $cleanPlan = [];
            foreach (['fiveHour', 'sevenDay'] as $w) {
                $pct = $plan[$w.'Pct'] ?? null;
                $at = $plan[$w.'ResetsAt'] ?? null;
                if (($pct !== null && ! self::isNumber($pct)) || ($at !== null && ! self::isNumber($at))) {
                    return null;
                }
                $cleanPlan[$w.'Pct'] = $pct === null ? null : round((float) min(max($pct, 0), 100), 1);
                $cleanPlan[$w.'ResetsAt'] = $at !== null && $at >= self::MIN_EPOCH && $at <= self::MAX_EPOCH ? (int) $at : null;
            }
            $cleanPlan['observedAt'] = (int) $observed;
            if ($cleanPlan['fiveHourPct'] === null && $cleanPlan['sevenDayPct'] === null) {
                $cleanPlan = null;
            }
        }

        return ['tokensToday' => $cleanTokens, 'plan' => $cleanPlan];
    }

    /** Most history entries kept per report (newest by date). */
    public const MAX_HISTORY = 35;

    /** Accepted history dates: today minus this many days up to tomorrow. */
    public const HISTORY_DAYS_BACK = 400;

    /**
     * The backfilled per-day token counts of a report: each entry is validated alone with the same
     * rules as tokensToday plus the date window; bad entries are dropped, never refused. Duplicate
     * dates keep the larger value per field; the newest 35 are returned, oldest first.
     *
     * @return list<array{date: string, input: int, output: int, cacheRead: int, cacheCreation: int}>
     */
    public static function cleanHistory(mixed $raw, CarbonInterface $today): array
    {
        if (! is_array($raw) || ! array_is_list($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $entry) {
            $clean = is_array($entry) ? self::cleanDay($entry, $today) : null;
            if ($clean === null) {
                continue;
            }
            $date = $clean['date'];
            if (isset($out[$date])) {
                foreach (self::TOKEN_FIELDS as $f) {
                    $out[$date][$f] = max($out[$date][$f], $clean[$f]);
                }
            } else {
                $out[$date] = $clean;
            }
        }
        ksort($out);

        return array_values(array_slice($out, -self::MAX_HISTORY));
    }

    /**
     * One day's counts when valid and inside the date window, else null.
     *
     * @param  array<mixed>  $entry
     * @return array{date: string, input: int, output: int, cacheRead: int, cacheCreation: int}|null
     */
    public static function cleanDay(array $entry, CarbonInterface $today): ?array
    {
        $date = $entry['date'] ?? null;
        if (! is_string($date) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        if ($date < $today->copy()->subDays(self::HISTORY_DAYS_BACK)->toDateString() || $date > $today->copy()->addDay()->toDateString()) {
            return null;
        }
        $clean = ['date' => $date];
        foreach (self::TOKEN_FIELDS as $field) {
            $v = $entry[$field] ?? null;
            if (! self::isNumber($v)) {
                return null;
            }
            $clean[$field] = (int) min(max($v, 0), self::MAX_TOKENS);
        }

        return $clean;
    }

    /** The helper's machine key (64 lowercase hex), or null. */
    public static function cleanMachineKey(mixed $raw): ?string
    {
        return is_string($raw) && preg_match('/^[0-9a-f]{64}$/', $raw) ? $raw : null;
    }

    private static function isNumber(mixed $v): bool
    {
        return (is_int($v) || is_float($v)) && is_finite((float) $v);
    }

    /**
     * Devices whose usage still counts.
     *
     * @param  iterable<Device>  $devices
     * @return Collection<int, Device>
     */
    private static function fresh(iterable $devices, CarbonInterface $now): Collection
    {
        $cutoff = $now->copy()->subHours(self::FRESH_HOURS);

        return collect($devices)->filter(fn ($d) => is_array($d->usage) && $d->usage_at !== null && $d->usage_at->gte($cutoff))->values();
    }

    /**
     * Today's tokens: the sum over devices reporting the latest date among them (each Mac counts
     * its own local day), split and with a total. Null when no device has reported any.
     *
     * @param  iterable<Device>  $devices
     */
    public static function tokensToday(iterable $devices, CarbonInterface $now): ?array
    {
        $rows = self::fresh($devices, $now)->map(fn ($d) => $d->usage['tokensToday'] ?? null)->filter(fn ($t) => is_array($t) && isset($t['date']));
        if ($rows->isEmpty()) {
            return null;
        }
        $date = $rows->max('date');
        $sum = array_fill_keys(self::TOKEN_FIELDS, 0);
        foreach ($rows->where('date', $date) as $t) {
            foreach (self::TOKEN_FIELDS as $f) {
                $sum[$f] += (int) ($t[$f] ?? 0);
            }
        }

        return $sum + ['total' => array_sum($sum), 'date' => $date];
    }

    /**
     * Fresh plan readings (≤ 12 h old) as [plan, device] pairs.
     *
     * @param  iterable<Device>  $devices
     * @return list<array{0: array<string, int|float|null>, 1: Device}>
     */
    private static function readings(iterable $devices, CarbonInterface $now): array
    {
        $oldest = $now->getTimestamp() - self::PLAN_MAX_AGE_HOURS * 3600;
        $out = [];
        foreach (self::fresh($devices, $now) as $d) {
            $plan = $d->usage['plan'] ?? null;
            if (is_array($plan) && ($plan['observedAt'] ?? 0) >= $oldest) {
                $out[] = [$plan, $d];
            }
        }

        return $out;
    }

    /**
     * A reading as it stands now: a window whose reset time has passed is back at 0 % (and its
     * old reset time is dropped), so the feed never shows a used-up window that has already reset.
     *
     * @param  array<string, int|float|null>  $plan
     * @return array<string, int|float|null>
     */
    public static function asOf(array $plan, CarbonInterface $now): array
    {
        foreach (['fiveHour', 'sevenDay'] as $w) {
            $at = $plan[$w.'ResetsAt'] ?? null;
            if ($at !== null && $at <= $now->getTimestamp()) {
                $plan[$w.'Pct'] = ($plan[$w.'Pct'] ?? null) === null ? null : 0.0;
                $plan[$w.'ResetsAt'] = null;
            }
        }

        return $plan;
    }

    /**
     * One person's newest fresh plan reading, as of now, or null.
     *
     * @param  iterable<Device>  $devices
     */
    public static function latestPlan(iterable $devices, CarbonInterface $now): ?array
    {
        $best = null;
        foreach (self::readings($devices, $now) as [$plan]) {
            if ($best === null || $plan['observedAt'] > $best['observedAt']) {
                $best = $plan;
            }
        }

        return $best === null ? null : self::asOf($best, $now);
    }

    /** Readings of one account sit this close together (seconds) in their reset times. */
    public const ACCOUNT_GAP = 600;

    /**
     * The team's shared plan. Readings are clustered by account: sorted by the weekly reset time
     * (else the 5-hour one; a reading with neither stands alone), a new cluster starts where the gap
     * to the previous reading is over 10 minutes. The cluster seen by the most people wins (a tie
     * goes to the one seen most recently) and its newest reading is returned as of now, with the
     * device it came from. So one person on a separate plan who reported last doesn't take over the
     * team gauge. Readings taken before their weekly window reset are dropped when a newer reading
     * of a different window exists, so the split after a weekly reset heals at once.
     *
     * @param  iterable<Device>  $devices
     * @return array{0: array<string, int|float|null>, 1: Device}|null
     */
    public static function teamPlan(iterable $devices, CarbonInterface $now): ?array
    {
        $readings = self::readings($devices, $now);
        $t = $now->getTimestamp();
        $readings = array_values(array_filter($readings, function ($r) use ($readings, $t) {
            $at = $r[0]['sevenDayResetsAt'] ?? null;
            if ($at === null || $at > $t) {
                return true;
            }
            foreach ($readings as $other) {
                $oat = $other[0]['sevenDayResetsAt'] ?? null;
                if ($other[0]['observedAt'] > $r[0]['observedAt'] && ($oat === null || abs($oat - $at) > self::ACCOUNT_GAP)) {
                    return false;
                }
            }

            return true;
        }));

        $clusters = [];
        $byKind = ['w' => [], 'h' => []];
        foreach ($readings as $r) {
            if (($r[0]['sevenDayResetsAt'] ?? null) !== null) {
                $byKind['w'][] = [$r[0]['sevenDayResetsAt'], $r];
            } elseif (($r[0]['fiveHourResetsAt'] ?? null) !== null) {
                $byKind['h'][] = [$r[0]['fiveHourResetsAt'], $r];
            } else {
                $clusters[] = [$r];
            }
        }
        foreach ($byKind as $list) {
            usort($list, fn ($a, $b) => $a[0] <=> $b[0]);
            $prev = null;
            foreach ($list as [$at, $r]) {
                if ($prev === null || $at - $prev > self::ACCOUNT_GAP) {
                    $clusters[] = [];
                }
                $clusters[array_key_last($clusters)][] = $r;
                $prev = $at;
            }
        }

        $best = null;
        foreach ($clusters as $cluster) {
            $users = [];
            $newest = null;
            foreach ($cluster as [$plan, $device]) {
                $users[$device->user_id] = true;
                if ($newest === null || $plan['observedAt'] > $newest[0]['observedAt']) {
                    $newest = [$plan, $device];
                }
            }
            $rank = [count($users), $newest[0]['observedAt']];
            if ($best === null || $rank > $best['rank']) {
                $best = ['rank' => $rank, 'pick' => $newest];
            }
        }

        return $best === null ? null : [self::asOf($best['pick'][0], $now), $best['pick'][1]];
    }
}
