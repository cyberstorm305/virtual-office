<?php

use App\Models\Company;
use App\Models\User;
use App\Models\Workspace;
use App\Support\TokenHistory;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

/** A separate office with an admin owner, made current. */
function lbOffice(string $slug = 'lb-office'): array
{
    $ws = Workspace::forceCreate(['name' => ucfirst($slug), 'slug' => $slug]);
    $team = Company::forceCreate(['workspace_id' => $ws->id, 'name' => 'T', 'slug' => $slug, 'accent' => '#75e6e2']);
    $owner = User::factory()->withTwoFactor()->create(['workspace_id' => $ws->id, 'company_id' => $team->id, 'name' => 'Owner']);
    $owner->forceFill(['is_admin' => true])->save();
    $ws->forceFill(['owner_id' => $owner->id])->save();
    app(CurrentWorkspace::class)->set($ws);

    return [$ws, $team, $owner];
}

function lbUser(Workspace $ws, Company $team, string $name, int $tokens): User
{
    $u = User::factory()->withTwoFactor()->create(['workspace_id' => $ws->id, 'company_id' => $team->id, 'name' => $name]);
    TokenHistory::record($u->id, 'key:a', TokenHistory::today($ws)->toDateString(), ['input' => $tokens], $ws->id);

    return $u;
}

beforeEach(fn () => Cache::flush());

it('puts this weeks ranked leaderboard in the feed', function () {
    [$ws, $team, $owner] = lbOffice();
    lbUser($ws, $team, 'Small', 10);
    $big = lbUser($ws, $team, 'Big', 30);

    $lb = $this->actingAs($owner)->getJson('/api/v1/office')->assertOk()->json('leaderboard');

    expect(array_column($lb['rows'], 'name'))->toBe(['Big', 'Small'])
        ->and(array_keys($lb['rows'][0]))->toBe(['userId', 'name', 'total', 'share'])
        ->and($lb['rows'][0]['userId'])->toBe($big->id)
        ->and($lb['rows'][0]['total'])->toBe(30)
        ->and($lb['rows'][0]['share'])->toEqualWithDelta(0.75, 0.0001);
});

it('dates the feed week by the office timezone, Monday to Sunday', function () {
    // Sunday 6 Dec 12:00 UTC is already Monday 7 Dec 01:00 in Auckland, still Sunday in London.
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-06 12:00:00', 'UTC'));

    [$nz, , $nzOwner] = lbOffice('lb-auckland');
    $nz->forceFill(['timezone' => 'Pacific/Auckland'])->save();
    expect($this->actingAs($nzOwner)->getJson('/api/v1/office')->assertOk()->json('leaderboard.weekOf'))->toBe('2026-12-07');

    app('auth')->forgetGuards();
    [$uk, , $ukOwner] = lbOffice('lb-london');
    $uk->forceFill(['timezone' => 'Europe/London'])->save();
    expect($this->actingAs($ukOwner)->getJson('/api/v1/office')->assertOk()->json('leaderboard.weekOf'))->toBe('2026-11-30');
});

it('caps the feed leaderboard at five rows', function () {
    [$ws, $team, $owner] = lbOffice();
    foreach (range(1, 7) as $i) {
        lbUser($ws, $team, "User $i", $i * 10);
    }

    $rows = $this->actingAs($owner)->getJson('/api/v1/office')->json('leaderboard.rows');

    expect($rows)->toHaveCount(5)->and($rows[0]['name'])->toBe('User 7');
});

it('drops the leaderboard when an admin unticks the setting', function () {
    [$ws, $team, $owner] = lbOffice();
    lbUser($ws, $team, 'A', 10);
    $this->actingAs($owner)->get('/admin/office')->assertOk()->assertSee('Show token leaderboard')
        ->assertSee('name="leaderboard" value="1" checked', false);

    $this->actingAs($owner)->put('/admin/office', ['name' => 'X', 'timezone' => 'UTC'])->assertRedirect();

    $this->actingAs($owner)->getJson('/api/v1/office')->assertOk()->assertJsonMissingPath('leaderboard');
    $this->actingAs($owner)->get('/admin/office')->assertDontSee('name="leaderboard" value="1" checked', false);

    $this->actingAs($owner)->put('/admin/office', ['name' => 'X', 'timezone' => 'UTC', 'leaderboard' => '1'])->assertRedirect();
    $this->actingAs($owner)->getJson('/api/v1/office')->assertJsonPath('leaderboard.rows.0.name', 'A');

    $this->actingAs($owner)->put('/admin/office', ['name' => 'X', 'timezone' => 'UTC', 'leaderboard' => '0'])->assertRedirect();
    $this->actingAs($owner)->getJson('/api/v1/office')->assertJsonMissingPath('leaderboard');
});

it('refuses a non-admin changing the setting', function () {
    [$ws, $team] = lbOffice();
    $member = User::factory()->withTwoFactor()->create(['workspace_id' => $ws->id, 'company_id' => $team->id]);

    $this->actingAs($member)->put('/admin/office', ['name' => 'X', 'timezone' => 'UTC', 'leaderboard' => '0'])->assertForbidden();
});

it('never shows another offices rows', function () {
    [$ws, $team, $owner] = lbOffice('office-a');
    lbUser($ws, $team, 'Mine', 10);
    [$ws2, $team2] = lbOffice('office-b');
    lbUser($ws2, $team2, 'Theirs', 999);
    app(CurrentWorkspace::class)->set($ws);

    $rows = $this->actingAs($owner)->getJson('/api/v1/office')->json('leaderboard.rows');

    expect(array_column($rows, 'name'))->toBe(['Mine']);
});
