<?php

use App\Models\OfficeSetting;
use App\Models\User;
use App\Models\Workspace;
use App\Support\TokenHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function lbRow(User $u, string $date, int $input): void
{
    TokenHistory::record($u->id, 'name:Mac', $date, ['input' => $input, 'output' => 0, 'cacheRead' => 0, 'cacheCreation' => 0], $u->workspace_id);
}

function lbToday(User $u)
{
    return TokenHistory::today(Workspace::find($u->workspace_id));
}

it('requires login', function () {
    $this->get('/leaderboard')->assertRedirect('/login');
});

it('ranks this week with position, tokens and share', function () {
    $this->travelTo(now()->setTimezone('UTC')->next('Wednesday')->setTime(12, 0));
    $me = member();
    $other = User::factory()->withTwoFactor()->create(['workspace_id' => $me->workspace_id, 'name' => 'Zed Small']);
    $monday = TokenHistory::weekStart(lbToday($me))->toDateString();
    lbRow($me, $monday, 750_000);
    lbRow($other, $monday, 250_000);

    $html = $this->actingAs($me)->get('/leaderboard')->assertOk()->getContent();
    expect(strpos($html, '1.'))->not->toBeFalse()
        ->and(strpos($html, e($me->name)))->toBeLessThan(strpos($html, 'Zed Small'));
    $this->actingAs($me)->get('/leaderboard')->assertSee('750k')->assertSee('250k')->assertSee('75%')->assertSee('25%')->assertSee('2.');
});

/** "This week (Mon 30 Nov – today)" for the week the test clock is in. */
function thisWeekLabel(): string
{
    return 'This week ('.now()->startOfWeek()->format('D j M').' – today)';
}

it('labels the current week "This week (Mon <date> – today)" and has no next link', function () {
    $this->travelTo(now()->setTimezone('UTC')->next('Wednesday')->setTime(12, 0));
    $me = member();

    $this->actingAs($me)->get('/leaderboard')->assertOk()
        ->assertSee(thisWeekLabel())
        ->assertSee('No tokens yet this week.')
        ->assertSee('aria-label="Previous week"', false)
        ->assertDontSee('aria-label="Next week"', false);
});

it('shows a past week with its label and both links', function () {
    $this->travelTo(now()->setTimezone('UTC')->next('Wednesday')->setTime(12, 0));
    $me = member();
    lbRow($me, '2026-11-25', 9000);

    $this->actingAs($me)->get('/leaderboard?week=2026-11-26')->assertOk()
        ->assertSee('Mon 23 Nov – Sun 29 Nov')
        ->assertSee('9k')
        ->assertSee('aria-label="Previous week"', false)
        ->assertSee('aria-label="Next week"', false)
        ->assertSee('week=2026-11-16', false);
    $this->actingAs($me)->get('/leaderboard?week=2026-11-23')->assertOk()->assertSee('Mon 23 Nov – Sun 29 Nov');
    $this->actingAs($me)->get('/leaderboard?week=2020-01-01')->assertOk()->assertSee('No tokens that week.');
});

it('clamps future and garbage weeks to the current one', function () {
    $this->travelTo(now()->setTimezone('UTC')->next('Wednesday')->setTime(12, 0));
    $me = member();

    foreach (['2099-01-05', 'garbage', '', '2026-13-45'] as $w) {
        $this->actingAs($me)->get('/leaderboard?week='.urlencode($w))->assertOk()->assertSee(thisWeekLabel());
    }
});

it('is hidden when the setting is off', function () {
    $me = member();
    $this->actingAs($me)->get('/history')->assertOk()->assertSee('>Leaderboard</a>', false);

    OfficeSetting::put('leaderboard', ['enabled' => false]);
    $this->actingAs($me)->get('/leaderboard')->assertNotFound();
    $this->actingAs($me)->get('/history')->assertOk()->assertDontSee('>Leaderboard</a>', false);
});

it('labels the current week the same way on a Monday', function () {
    $this->travelTo(now()->setTimezone('UTC')->next('Monday')->setTime(9, 0));
    $this->actingAs(member())->get('/leaderboard')->assertOk()->assertSee(thisWeekLabel());
});
