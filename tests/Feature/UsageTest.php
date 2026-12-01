<?php

use App\Models\Agent;
use App\Models\User;
use App\Models\Workspace;
use App\Support\DeviceUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

// One frozen second per test: the helpers below read the clock more than once.
beforeEach(fn () => $this->freezeSecond());

function usageTokens(array $over = []): array
{
    return array_merge(['input' => 100, 'output' => 20, 'cacheRead' => 3000, 'cacheCreation' => 400, 'date' => now()->toDateString()], $over);
}

function usagePlan(array $over = []): array
{
    return array_merge(['fiveHourPct' => 34.2, 'fiveHourResetsAt' => now()->addHours(2)->timestamp,
        'sevenDayPct' => 61, 'sevenDayResetsAt' => now()->addDays(3)->timestamp, 'observedAt' => now()->timestamp], $over);
}

function reportUsage(string $token, mixed $usage, array $sessions = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken($token)->postJson('/api/v1/report', ['sessions' => $sessions, 'usage' => $usage]);
}

function usageFeed(User $as): array
{
    app('auth')->forgetGuards();

    return test()->actingAs($as)->getJson('/api/v1/office')->assertOk()->json();
}

function usagePerson(array $feed, User $u): array
{
    return collect($feed['people'])->firstWhere('id', $u->id);
}

it('stores usage on the device with last_seen_at', function () {
    [$device, $t] = pairedDevice();
    reportUsage($t, ['tokensToday' => usageTokens(), 'plan' => usagePlan(), 'extra' => 'dropped'], [s('a')])->assertNoContent();

    $device->refresh();
    expect($device->usage)->toEqual(['tokensToday' => usageTokens(), 'plan' => usagePlan()])
        ->and($device->usage_at->equalTo($device->last_seen_at))->toBeTrue();
});

it('ignores malformed usage without refusing the report', function (mixed $usage) {
    [$device, $t] = pairedDevice();
    reportUsage($t, ['tokensToday' => usageTokens(), 'plan' => null]);
    $before = $device->fresh()->usage;

    reportUsage($t, $usage, [s('a')])->assertNoContent();

    expect($device->fresh()->usage)->toBe($before)
        ->and(Agent::where('device_id', $device->id)->count())->toBe(1);
})->with([
    'a string' => ['lots'],
    'a list' => [[1, 2]],
    'string tokens' => [['tokensToday' => usageTokens(['input' => '100'])]],
    'missing field' => [['tokensToday' => array_diff_key(usageTokens(), ['output' => 1])]],
    'bad date' => [['tokensToday' => usageTokens(['date' => '2026-02-31'])]],
    'boolean pct' => [['tokensToday' => usageTokens(), 'plan' => usagePlan(['fiveHourPct' => true])]],
    'no observedAt' => [['tokensToday' => usageTokens(), 'plan' => usagePlan(['observedAt' => null])]],
    'plan not an object' => [['tokensToday' => usageTokens(), 'plan' => 'max']],
]);

it('clamps odd numbers', function () {
    $u = DeviceUsage::clean(['tokensToday' => usageTokens(['input' => -5, 'output' => 1e15]), 'plan' => usagePlan(['fiveHourPct' => 140, 'sevenDayPct' => -3, 'fiveHourResetsAt' => 12])]);
    expect($u['tokensToday']['input'])->toBe(0)
        ->and($u['tokensToday']['output'])->toBe(DeviceUsage::MAX_TOKENS)
        ->and($u['plan']['fiveHourPct'])->toBe(100.0)
        ->and($u['plan']['sevenDayPct'])->toBe(0.0)
        ->and($u['plan']['fiveHourResetsAt'])->toBeNull();
    expect(DeviceUsage::clean(['tokensToday' => null, 'plan' => usagePlan(['fiveHourPct' => null, 'sevenDayPct' => null])]))
        ->toBe(['tokensToday' => null, 'plan' => null]);
});

it('keeps the stored usage when a report has none', function () {
    [$device, $t] = pairedDevice();
    reportUsage($t, ['tokensToday' => usageTokens()]);
    sendReport($t, [s('a')])->assertNoContent();
    expect($device->fresh()->usage['tokensToday'])->toBe(usageTokens());
});

it('sums tokens over a person’s Macs on the latest date and picks their newest plan', function () {
    $u = member();
    [, $a] = pairedDevice($u);
    [, $b] = pairedDevice($u);
    [, $c] = pairedDevice($u);
    reportUsage($a, ['tokensToday' => usageTokens(), 'plan' => usagePlan(['fiveHourPct' => 10, 'observedAt' => now()->timestamp - 600])]);
    reportUsage($b, ['tokensToday' => usageTokens(['input' => 1]), 'plan' => usagePlan(['fiveHourPct' => 20, 'observedAt' => now()->timestamp - 60])]);
    reportUsage($c, ['tokensToday' => usageTokens(['input' => 999, 'date' => now()->subDay()->toDateString()]), 'plan' => null]);

    $usage = usagePerson(usageFeed($u), $u)['usage'];
    expect($usage['tokensToday'])->toBe(['input' => 101, 'output' => 40, 'cacheRead' => 6000, 'cacheCreation' => 800, 'total' => 6941, 'date' => now()->toDateString()])
        ->and($usage['plan']['fiveHourPct'])->toEqual(20);
});

it('leaves out usage reported more than 26 hours ago and plans older than 12 hours', function () {
    $u = member();
    [$old, $a] = pairedDevice($u);
    [$stale, $b] = pairedDevice($u);
    reportUsage($a, ['tokensToday' => usageTokens()]);
    $old->forceFill(['usage_at' => now()->subHours(27)])->save();
    reportUsage($b, ['tokensToday' => null, 'plan' => usagePlan(['observedAt' => now()->subHours(13)->timestamp])]);

    expect(usagePerson(usageFeed($u), $u)['usage'])->toBeNull();
    $f = usageFeed($u);
    expect($f['usageOverall'])->toBe(['tokensToday' => null, 'plan' => null]);
});

it('gives the office total and the shared plan with who saw it', function () {
    Workspace::where('slug', 'initech')->update(['shared_plan' => true]);
    $dana = User::factory()->withTwoFactor()->create(['name' => 'Dana Reyes']);
    $priya = User::factory()->withTwoFactor()->create(['name' => 'Priya Shah']);
    [, $a] = pairedDevice($dana);
    [, $b] = pairedDevice($priya);
    reportUsage($a, ['tokensToday' => usageTokens(), 'plan' => usagePlan(['fiveHourPct' => 30, 'observedAt' => now()->timestamp - 300])]);
    reportUsage($b, ['tokensToday' => usageTokens(['input' => 5]), 'plan' => usagePlan(['fiveHourPct' => 34.2, 'observedAt' => now()->timestamp - 5])]);

    $f = usageFeed($dana);
    expect($f['sharedPlan'])->toBeTrue()
        ->and($f['usageOverall']['tokensToday']['input'])->toBe(105)
        ->and($f['usageOverall']['tokensToday']['total'])->toBe(3520 + 3425)
        ->and($f['usageOverall']['plan']['fiveHourPct'])->toEqual(34.2)
        ->and($f['usageOverall']['plan']['observedBy'])->toBe('Priya')
        ->and(usagePerson($f, $dana)['usage']['plan']['fiveHourPct'])->toEqual(30);
});

it('sends no overall plan when the plan is not shared, but still the token total', function () {
    Workspace::where('slug', 'initech')->update(['shared_plan' => false]);
    $u = member();
    [, $a] = pairedDevice($u);
    reportUsage($a, ['tokensToday' => usageTokens(), 'plan' => usagePlan()]);

    $f = usageFeed($u);
    expect($f['sharedPlan'])->toBeFalse()
        ->and($f['usageOverall']['plan'])->toBeNull()
        ->and($f['usageOverall']['tokensToday']['total'])->toBe(3520)
        ->and(usagePerson($f, $u)['usage']['plan']['sevenDayPct'])->toEqual(61);
});

it('defaults to a shared plan', function () {
    expect(config('office.shared_plan'))->toBeFalse();
});

it('treats an empty usage object as no usage and keeps the stored value', function () {
    [$device, $t] = pairedDevice();
    reportUsage($t, ['tokensToday' => usageTokens()]);
    reportUsage($t, [])->assertNoContent();
    expect(DeviceUsage::clean([]))->toBeNull()
        ->and($device->fresh()->usage['tokensToday'])->toBe(usageTokens());
});

it('shows a window whose reset time has passed at 0 % with no reset time', function () {
    Workspace::where('slug', 'initech')->update(['shared_plan' => true]);
    $u = member();
    [, $t] = pairedDevice($u);
    reportUsage($t, ['tokensToday' => null, 'plan' => usagePlan([
        'fiveHourPct' => 97, 'fiveHourResetsAt' => now()->subMinute()->timestamp, 'observedAt' => now()->subHours(2)->timestamp,
    ])]);

    $f = usageFeed($u);
    foreach ([usagePerson($f, $u)['usage']['plan'], $f['usageOverall']['plan']] as $plan) {
        expect($plan['fiveHourPct'])->toEqual(0)
            ->and($plan['fiveHourResetsAt'])->toBeNull()
            ->and($plan['sevenDayPct'])->toEqual(61)
            ->and($plan['sevenDayResetsAt'])->not->toBeNull();
    }
});

function teamOf(int $n): array
{
    return collect(range(1, $n))->map(fn ($i) => pairedDevice(User::factory()->withTwoFactor()->create(['name' => "P$i Person"]))[1])->all();
}

it('picks the team plan from the account most people report, not just the newest reading', function (int $a, int $b) {
    Workspace::where('slug', 'initech')->update(['shared_plan' => true]);
    [$t1, $t2, $t3] = teamOf(3);
    $solo = 1_800_400_000;
    reportUsage($t1, ['plan' => usagePlan(['sevenDayResetsAt' => $a, 'fiveHourPct' => 30, 'observedAt' => now()->timestamp - 600])]);
    reportUsage($t2, ['plan' => usagePlan(['sevenDayResetsAt' => $b, 'fiveHourPct' => 33, 'observedAt' => now()->timestamp - 300])]);
    reportUsage($t3, ['plan' => usagePlan(['sevenDayResetsAt' => $solo, 'fiveHourPct' => 5, 'observedAt' => now()->timestamp - 5])]);

    $plan = usageFeed(User::first())['usageOverall']['plan'];
    expect($plan['fiveHourPct'])->toEqual(33)->and($plan['observedBy'])->toBe('P2');
})->with([
    'same reset time' => [1_800_000_000, 1_800_000_000],
    '40 s jitter' => [1_800_000_000, 1_800_000_040],
    'straddling a 300 s boundary' => [1_800_000_140, 1_800_000_160],
]);

it('heals the split after a weekly reset: the pre-reset readings no longer win', function () {
    Workspace::where('slug', 'initech')->update(['shared_plan' => true]);
    [$t1, $t2, $t3] = teamOf(3);
    $old = now()->subMinutes(5)->timestamp;          // the week that just ended
    $new = now()->addDays(7)->subMinutes(5)->timestamp;
    reportUsage($t1, ['plan' => usagePlan(['sevenDayResetsAt' => $old, 'sevenDayPct' => 99, 'fiveHourPct' => 70, 'observedAt' => now()->timestamp - 3600])]);
    reportUsage($t2, ['plan' => usagePlan(['sevenDayResetsAt' => $old, 'sevenDayPct' => 99, 'fiveHourPct' => 71, 'observedAt' => now()->timestamp - 1800])]);
    reportUsage($t3, ['plan' => usagePlan(['sevenDayResetsAt' => $new, 'sevenDayPct' => 1, 'fiveHourPct' => 4, 'observedAt' => now()->timestamp - 60])]);

    $plan = usageFeed(User::first())['usageOverall']['plan'];
    expect($plan['observedBy'])->toBe('P3')
        ->and($plan['sevenDayPct'])->toEqual(1)
        ->and($plan['fiveHourPct'])->toEqual(4);
});

it('keeps two accounts apart when their reset times are more than 10 minutes apart', function () {
    Workspace::where('slug', 'initech')->update(['shared_plan' => true]);
    [$t1, $t2, $t3] = teamOf(3);
    reportUsage($t1, ['plan' => usagePlan(['sevenDayResetsAt' => 1_800_000_000, 'fiveHourPct' => 10, 'observedAt' => now()->timestamp - 900])]);
    reportUsage($t2, ['plan' => usagePlan(['sevenDayResetsAt' => 1_800_000_601, 'fiveHourPct' => 20, 'observedAt' => now()->timestamp - 600])]);
    reportUsage($t3, ['plan' => usagePlan(['sevenDayResetsAt' => 1_800_001_202, 'fiveHourPct' => 30, 'observedAt' => now()->timestamp - 60])]);

    expect(usageFeed(User::first())['usageOverall']['plan']['fiveHourPct'])->toEqual(30);   // three 1-person accounts: newest wins
});

it('breaks a tie between accounts by the newest reading, and falls back to the 5-hour reset', function () {
    Workspace::where('slug', 'initech')->update(['shared_plan' => true]);
    $ann = User::factory()->withTwoFactor()->create(['name' => 'Ann Lee']);
    $bo = User::factory()->withTwoFactor()->create(['name' => 'Bo Diaz']);
    [, $a] = pairedDevice($ann);
    [, $b] = pairedDevice($bo);
    reportUsage($a, ['plan' => usagePlan(['sevenDayPct' => null, 'sevenDayResetsAt' => null, 'fiveHourResetsAt' => now()->addHour()->timestamp, 'fiveHourPct' => 10, 'observedAt' => now()->timestamp - 60])]);
    reportUsage($b, ['plan' => usagePlan(['sevenDayPct' => null, 'sevenDayResetsAt' => null, 'fiveHourResetsAt' => now()->addHours(3)->timestamp, 'fiveHourPct' => 20, 'observedAt' => now()->timestamp - 10])]);

    expect(usageFeed($ann)['usageOverall']['plan'])->fiveHourPct->toEqual(20)->observedBy->toBe('Bo');
});
