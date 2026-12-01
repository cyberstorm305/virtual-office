<?php

namespace App\Support;

use App\Models\Device;
use App\Models\OfficeSetting;
use App\Models\TokenDay;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/** Per-day token history: writes (callers hold a transaction) and range queries. */
class TokenHistory
{
    /** Distinct machines kept per person: more than anyone owns, few enough that a rotating key can't flood history. */
    public const MAX_MACHINES_PER_USER = 20;

    private const FIELDS = ['input' => 'input', 'output' => 'output', 'cacheRead' => 'cache_read', 'cacheCreation' => 'cache_creation'];

    public static function machineFor(Device $device, ?string $machineKey): string
    {
        return $machineKey !== null && $machineKey !== '' ? "key:$machineKey" : "name:{$device->name}";
    }

    /**
     * Whether $machine may hold token days for the user: one already on record always may, a new one only
     * while the user has fewer than MAX_MACHINES_PER_USER. $replaces is a machine the new one takes over
     * (the device's old name row), so adopting it never counts as growth.
     */
    public static function mayRecordFor(int $userId, string $machine, ?string $replaces = null): bool
    {
        $mine = TokenDay::where('user_id', $userId);

        return (clone $mine)->where('machine', $machine)->exists()
            || (clone $mine)->when($replaces !== null, fn ($q) => $q->where('machine', '!=', $replaces))
                ->distinct()->count('machine') < self::MAX_MACHINES_PER_USER;
    }

    /**
     * Store the counts for (user, machine, date), keeping the larger value per field so a lower or
     * repeated report never lowers history.
     *
     * @param  array{input?:int,output?:int,cacheRead?:int,cacheCreation?:int}  $counts
     */
    public static function record(int $userId, string $machine, string $date, array $counts, ?int $workspaceId = null): void
    {
        $incoming = [];
        foreach (self::FIELDS as $key => $column) {
            $incoming[$column] = max(0, (int) ($counts[$key] ?? 0));
        }

        $row = TokenDay::where(['user_id' => $userId, 'machine' => $machine, 'date' => $date])->lockForUpdate()->first();

        if ($row === null) {
            $row = new TokenDay(['user_id' => $userId, 'machine' => $machine, 'date' => $date] + $incoming);
            $row->workspace_id = $workspaceId ?? User::whereKey($userId)->value('workspace_id');
            $row->save();

            return;
        }

        foreach ($incoming as $column => $value) {
            $row->{$column} = max((int) $row->{$column}, $value);
        }
        if ($row->isDirty()) {
            $row->save();
        }
    }

    /** Fold every `name:<deviceName>` row of the user into the `$key` rows (max per field), then drop them. */
    public static function adoptNameRows(int $userId, string $deviceName, string $key): void
    {
        $rows = TokenDay::where(['user_id' => $userId, 'machine' => "name:$deviceName"])->lockForUpdate()->get();

        foreach ($rows as $old) {
            self::record($userId, $key, $old->date instanceof \DateTimeInterface ? $old->date->format('Y-m-d') : substr((string) $old->date, 0, 10), [
                'input' => $old->input, 'output' => $old->output,
                'cacheRead' => $old->cache_read, 'cacheCreation' => $old->cache_creation,
            ], $old->workspace_id);
            $old->delete();
        }
    }

    /** The current date at the start of day in the workspace's timezone. */
    public static function today(Workspace $w): CarbonImmutable
    {
        return CarbonImmutable::now($w->timezone)->startOfDay();
    }

    /** The Monday on or before the date (plain local date). */
    public static function weekStart(CarbonInterface $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date->format('Y-m-d'))->startOfWeek(CarbonInterface::MONDAY);
    }

    /**
     * Per-user totals over an inclusive date range (null = unbounded), biggest first, then by name.
     *
     * @return Collection<int, array{userId:int,name:string,input:int,output:int,cacheRead:int,cacheCreation:int,total:int}>
     */
    public static function totals(?string $from, ?string $to): Collection
    {
        $sum = 'COALESCE(SUM(token_days.input),0) + COALESCE(SUM(token_days.output),0)'
            .' + COALESCE(SUM(token_days.cache_read),0) + COALESCE(SUM(token_days.cache_creation),0)';

        return self::inRange(TokenDay::query(), $from, $to)
            ->join('users', 'users.id', '=', 'token_days.user_id')
            ->selectRaw('token_days.user_id as user_id, users.name as name,'
                .' COALESCE(SUM(token_days.input),0) as input, COALESCE(SUM(token_days.output),0) as output,'
                .' COALESCE(SUM(token_days.cache_read),0) as cache_read, COALESCE(SUM(token_days.cache_creation),0) as cache_creation,'
                ." ($sum) as total")
            ->groupBy('token_days.user_id', 'users.name')
            ->havingRaw("($sum) > 0")
            ->orderByRaw("($sum) desc")
            ->orderBy('users.name')
            ->get()
            ->map(fn ($r) => [
                'userId' => (int) $r->user_id, 'name' => (string) $r->name,
                'input' => (int) $r->input, 'output' => (int) $r->output,
                'cacheRead' => (int) $r->cache_read, 'cacheCreation' => (int) $r->cache_creation,
                'total' => (int) $r->total,
            ])
            ->values();
    }

    /**
     * Non-zero per-user, per-date totals over an inclusive range, ordered by date then user.
     *
     * @return Collection<int, array{date:string,userId:int,total:int}>
     */
    public static function daily(string $from, string $to): Collection
    {
        $sum = 'SUM(token_days.input + token_days.output + token_days.cache_read + token_days.cache_creation)';

        return self::inRange(TokenDay::query(), $from, $to)
            ->selectRaw("token_days.date as date, token_days.user_id as user_id, $sum as total")
            ->groupBy('token_days.date', 'token_days.user_id')
            ->havingRaw("$sum > 0")
            ->orderBy('token_days.date')
            ->orderBy('token_days.user_id')
            ->get()
            ->map(fn ($r) => ['date' => substr((string) $r->date, 0, 10), 'userId' => (int) $r->user_id, 'total' => (int) $r->total])
            ->values();
    }

    /**
     * Totals for the Monday-to-Sunday week starting at $monday, each row with `share` (0-1 of the whole
     * week's team total, 0 when that is 0). The limit (when > 0) cuts rows only, never the denominator.
     *
     * @return Collection<int, array<string,mixed>>
     */
    public static function week(string $monday, int $limit = 0): Collection
    {
        $rows = self::totals($monday, CarbonImmutable::parse($monday)->addDays(6)->toDateString());
        $team = $rows->sum('total');

        $rows = $rows->map(fn ($r) => $r + ['share' => $team > 0 ? $r['total'] / $team : 0.0]);

        return $limit > 0 ? $rows->take($limit)->values() : $rows->values();
    }

    /** Whether the office shows the token leaderboard (office setting `leaderboard`; absent = on). */
    public static function leaderboardEnabled(): bool
    {
        return (bool) (OfficeSetting::get('leaderboard')['enabled'] ?? true);
    }

    /**
     * The feed's weekly top 5: {weekOf, rows:[{userId,name,total,share}]}, cached 60 s per workspace and week.
     *
     * @return array{weekOf:string,rows:array<int,array{userId:int,name:string,total:int,share:float|int}>}
     */
    public static function feedLeaderboard(Workspace $w): array
    {
        $weekOf = self::weekStart(self::today($w))->toDateString();

        return Cache::remember("leaderboard:{$w->id}:{$weekOf}", 60, fn () => [
            'weekOf' => $weekOf,
            'rows' => self::week($weekOf, 5)
                ->map(fn ($r) => ['userId' => $r['userId'], 'name' => $r['name'], 'total' => $r['total'], 'share' => $r['share']])
                ->all(),
        ]);
    }

    private static function inRange($query, ?string $from, ?string $to)
    {
        if ($from !== null) {
            $query->where('token_days.date', '>=', $from);
        }
        if ($to !== null) {
            $query->where('token_days.date', '<=', $to);
        }

        return $query;
    }
}
