<?php

use App\Models\User;
use App\Models\Workspace;
use App\Support\TokenHistory;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function seedDay(User $u, string $machine, string $date, int $i = 0, int $o = 0, int $r = 0, int $c = 0): void
{
    TokenHistory::record($u->id, $machine, $date, ['input' => $i, 'output' => $o, 'cacheRead' => $r, 'cacheCreation' => $c]);
}

it('sums totals across machines and dates within inclusive bounds', function () {
    $a = member();
    seedDay($a, 'key:a', '2026-11-29', 1000);
    seedDay($a, 'key:a', '2026-11-30', 1, 2, 3, 4);
    seedDay($a, 'key:b', '2026-11-30', 10, 20, 30, 40);
    seedDay($a, 'key:a', '2026-12-06', 100);
    seedDay($a, 'key:a', '2026-12-07', 5000);

    $rows = TokenHistory::totals('2026-11-30', '2026-12-06');

    expect($rows)->toHaveCount(1);
    expect($rows[0])->toBe([
        'userId' => $a->id, 'name' => $a->name,
        'input' => 111, 'output' => 22, 'cacheRead' => 33, 'cacheCreation' => 44, 'total' => 210,
    ]);
});

it('treats null bounds as all time', function () {
    $a = member();
    seedDay($a, 'key:a', '2025-01-01', 5);
    seedDay($a, 'key:a', '2026-12-01', 7);

    expect(TokenHistory::totals(null, null)[0]['total'])->toBe(12)
        ->and(TokenHistory::totals('2026-01-01', null)[0]['total'])->toBe(7)
        ->and(TokenHistory::totals(null, '2025-12-31')[0]['total'])->toBe(5);
});

it('sorts by total desc then name asc and omits zero users', function () {
    $z = User::factory()->withTwoFactor()->create(['name' => 'Zed']);
    $b = User::factory()->withTwoFactor()->create(['name' => 'Bea']);
    $big = User::factory()->withTwoFactor()->create(['name' => 'Yan']);
    $none = User::factory()->withTwoFactor()->create(['name' => 'Nil']);
    $zero = User::factory()->withTwoFactor()->create(['name' => 'Zero']);
    seedDay($z, 'key:a', '2026-12-01', 10);
    seedDay($b, 'key:a', '2026-12-01', 10);
    seedDay($big, 'key:a', '2026-12-01', 50);
    seedDay($zero, 'key:a', '2026-12-01', 0);

    expect(TokenHistory::totals(null, null)->pluck('name')->all())->toBe(['Yan', 'Bea', 'Zed']);
});

it('returns daily non-zero totals ordered by date then user', function () {
    $a = member();
    $b = member();
    seedDay($b, 'key:a', '2026-12-02', 5);
    seedDay($a, 'key:a', '2026-12-02', 1, 1);
    seedDay($a, 'key:b', '2026-12-02', 0, 0, 3);
    seedDay($a, 'key:a', '2026-12-01', 4);
    seedDay($a, 'key:a', '2026-12-03', 0);
    seedDay($a, 'key:a', '2026-11-30', 9);

    expect(TokenHistory::daily('2026-12-01', '2026-12-03')->all())->toBe([
        ['date' => '2026-12-01', 'userId' => $a->id, 'total' => 4],
        ['date' => '2026-12-02', 'userId' => min($a->id, $b->id), 'total' => 5],
        ['date' => '2026-12-02', 'userId' => max($a->id, $b->id), 'total' => 5],
    ]);
});

it('finds the Monday on or before a date', function () {
    expect(TokenHistory::weekStart(CarbonImmutable::parse('2026-12-06'))->toDateString())->toBe('2026-11-30')
        ->and(TokenHistory::weekStart(CarbonImmutable::parse('2026-11-30'))->toDateString())->toBe('2026-11-30')
        ->and(TokenHistory::weekStart(Carbon::parse('2026-12-02 15:00'))->toDateString())->toBe('2026-11-30');
});

it('computes today in the workspace timezone', function () {
    Carbon::setTestNow('2026-12-06 23:30:00 UTC');
    CarbonImmutable::setTestNow('2026-12-06 23:30:00 UTC');

    $w = new Workspace(['timezone' => 'Europe/London']);
    expect(TokenHistory::today($w)->toDateString())->toBe('2026-12-06');
    $w->timezone = 'Pacific/Auckland';
    expect(TokenHistory::today($w)->toDateString())->toBe('2026-12-07');

    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

it('adds shares to the week and cuts to the limit', function () {
    $a = member();
    $b = member();
    $c = member();
    seedDay($a, 'key:a', '2026-11-30', 50);
    seedDay($b, 'key:a', '2026-12-06', 30);
    seedDay($c, 'key:a', '2026-12-02', 20);
    seedDay($c, 'key:a', '2026-12-07', 999);

    $full = TokenHistory::week('2026-11-30');
    expect($full)->toHaveCount(3)->and(array_sum($full->pluck('share')->all()))->toEqualWithDelta(1.0, 1e-9);

    $top = TokenHistory::week('2026-11-30', 2);
    expect($top)->toHaveCount(2)
        ->and($top[0]['share'])->toEqualWithDelta(0.5, 1e-9)
        ->and($top[1]['share'])->toEqualWithDelta(0.3, 1e-9)
        ->and(TokenHistory::week('2030-01-07'))->toHaveCount(0);
});
