<?php

use App\Models\Company;
use App\Support\Tenancy\CurrentWorkspace;
use App\Models\User;
use App\Support\TokenFormat;
use App\Support\TokenHistory;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function dayRow(User $u, int $daysAgo, array $c = [], string $machine = 'name:Mac'): void
{
    TokenHistory::record($u->id, $machine, TokenHistory::today(Workspace::find($u->workspace_id))->subDays($daysAgo)->toDateString(), $c + ['input' => 0, 'output' => 0, 'cacheRead' => 0, 'cacheCreation' => 0], $u->workspace_id);
}

it('redirects guests to login and users without 2FA to the gate', function () {
    $this->get('/history')->assertRedirect('/login');
    $this->actingAs(User::factory()->create())->get('/history')->assertRedirect();
});

it('lists people biggest first with range, all-time and team totals', function () {
    $me = member();
    $other = User::factory()->withTwoFactor()->create(['workspace_id' => $me->workspace_id, 'name' => 'Zed Small']);
    dayRow($me, 1, ['input' => 1_000_000, 'output' => 500_000]);
    dayRow($me, 100, ['input' => 2_000_000]);
    dayRow($other, 2, ['output' => 3000]);

    $html = $this->actingAs($me)->get('/history')->assertOk()->getContent();
    expect(strpos($html, e($me->name)))->toBeLessThan(strpos($html, 'Zed Small'));
    $this->actingAs($me)->get('/history')
        ->assertSee('1.5M')      // my 30d total
        ->assertSee('3.5M')      // my all-time
        ->assertSee('3k')        // other
        ->assertSee('Team')
        ->assertSee('1.5M', false)
        ->assertSee('aria-current="page"', false);
});

it('honours the range and falls back to 30d', function () {
    $me = member();
    dayRow($me, 3, ['input' => 1000]);
    dayRow($me, 8, ['input' => 5_000_000]);
    dayRow($me, 200, ['input' => 7_000_000]);

    $this->actingAs($me)->get('/history?range=7d')->assertOk()->assertSee('1k')->assertDontSee('5M');
    $this->actingAs($me)->get('/history?range=30d')->assertOk()->assertSee('5M')->assertDontSee('7M</td>', false);
    $this->actingAs($me)->get('/history?range=bogus')->assertOk()->assertSee('5M');
    $this->actingAs($me)->get('/history?range=all')->assertOk()->assertSee('12M');
});

it('gives each row a hover breakdown', function () {
    $me = member();
    dayRow($me, 1, ['input' => 1100, 'output' => 2200, 'cacheRead' => 3300, 'cacheCreation' => 4400]);

    $this->actingAs($me)->get('/history')->assertOk()
        ->assertSee('title="input 1.1k · output 2.2k · cache read 3.3k · cache creation 4.4k"', false);
});

it('draws the chart with an accessible table', function () {
    $me = member();
    dayRow($me, 1, ['input' => 1000]);

    $this->actingAs($me)->get('/history')->assertOk()
        ->assertSee('<svg', false)->assertSee('role="img"', false)->assertSee('<details', false);
});

it('shows the empty state', function () {
    $this->actingAs(member())->get('/history')->assertOk()
        ->assertSee('No history yet. It fills in as Macs report. Reinstall the helper to bring in the last month.');
});

it('never shows another workspace', function () {
    $me = member();
    dayRow($me, 1, ['input' => 1000]);

    $ws2 = Workspace::forceCreate(['name' => 'Other', 'slug' => 'other-office']);
    $team2 = Company::forceCreate(['workspace_id' => $ws2->id, 'name' => 'T', 'slug' => 'other-office', 'accent' => '#75e6e2']);
    $stranger = User::factory()->withTwoFactor()->create(['workspace_id' => $ws2->id, 'company_id' => $team2->id, 'name' => 'Outsider Person']);
    TokenHistory::record($stranger->id, 'key:a', TokenHistory::today($ws2)->toDateString(), ['input' => 9_000_000], $ws2->id);
    app(CurrentWorkspace::class)->set(Workspace::find($me->workspace_id));

    $this->actingAs($me)->get('/history')->assertOk()->assertDontSee('Outsider Person')->assertDontSee('9M');
});

it('formats tokens like the office', function (float|int $n, string $out) {
    expect(TokenFormat::short($n))->toBe($out);
})->with([[0, '0'], [842, '842'], [1000, '1k'], [12_345, '12.3k'], [99_960, '100k'], [999_949, '1000k'], [999_950, '1M'], [12_300_000, '12.3M'], [150_400_000, '150M'], [1_250_000_000, '1.3B'], [-5, '0']]);

it('includes a row dated tomorrow in every range without crashing', function () {
    $me = member();
    dayRow($me, -1, ['input' => 4_000_000]);

    foreach (['', '?range=all', '?range=7d'] as $q) {
        $this->actingAs($me)->get('/history'.$q)->assertOk()->assertSee($me->name)->assertSee('4M');
    }

    // 7 days means 7 dates ending at the latest (tomorrow), never 8.
    $tomorrow = TokenHistory::today(Workspace::find($me->workspace_id))->addDay()->toDateString();
    $this->actingAs($me)->get('/history?range=7d')
        ->assertViewHas('dates', fn ($d) => count($d) === 7 && end($d) === $tomorrow);
    $html = $this->actingAs($me)->get('/history?range=7d')->getContent();
    expect(substr_count($html, '<g>'))->toBe(7);
});

it('shows the all-time column once on the all range and draws no sliver for zero days', function () {
    $me = member();
    dayRow($me, 1, ['input' => 1000]);

    $html = $this->actingAs($me)->get('/history?range=all')->assertOk()->getContent();
    expect(substr_count($html, '>All time</th>'))->toBe(1)->and(substr_count($html, 'height="0.5"'))->toBe(0);
});

/** The chart's x-axis labels, in order. */
function xLabels(string $html): array
{
    preg_match_all('#<text class="x[^"]*"[^>]*>([^<]+)</text>#', $html, $m);

    return $m[1];
}

it('labels every day on the 7-day chart and every week on the 30- and 90-day charts', function () {
    $me = member();
    dayRow($me, 1, ['input' => 1000]);

    $html7 = $this->actingAs($me)->get('/history?range=7d')->assertOk()->getContent();
    expect(xLabels($html7))->toHaveCount(7);

    $html30 = $this->actingAs($me)->get('/history?range=30d')->getContent();
    expect(xLabels($html30))->toHaveCount(5);     // 30 days, one label a week, ending on the latest day

    $html90 = $this->actingAs($me)->get('/history?range=90d')->getContent();
    expect(xLabels($html90))->toHaveCount(13);

    $last = TokenHistory::today(Workspace::find($me->workspace_id))->format('j M');
    $labels30 = xLabels($html30);
    expect(end($labels30))->toBe($last);
});

it('keeps the axis text readable on phones', function () {
    $me = member();
    dayRow($me, 1, ['input' => 1000]);

    $html = $this->actingAs($me)->get('/history?range=90d')->assertOk()->getContent();
    // The SVG scales down with its viewBox, so phones get bigger viewBox text and every other x label.
    expect($html)->toMatch('/@media \(max-width: 600px\) \{[^}]*svg\.chart text \{ font-size: 2\dpx/')
        ->toContain('class="x alt"');
});
