<?php

use App\Models\Agent;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function feed(?User $as = null): array
{
    app('auth')->forgetGuards();

    return test()->actingAs($as ?? member())->getJson('/api/v1/office')->assertOk()->json();
}

it('reports presence going true then false', function () {
    $user = member();
    [, $t] = pairedDevice($user);
    sendReport($t, [s('a')]);

    expect(feed($user)['people'][0]['online'])->toBeTrue();
    $this->travel(91)->seconds();
    expect(feed($user)['people'][0]['online'])->toBeFalse();
});

it('marks agents of a stale device offline and out of waiting', function () {
    $user = member();
    [, $t] = pairedDevice($user);
    sendReport($t, [s('a', ['state' => 'waiting'])]);
    expect(feed($user)['people'][0]['waiting'])->toBe(1);

    $this->travel(91)->seconds();
    $f = feed($user);
    expect($f['agents'][0]['offline'])->toBeTrue()
        ->and($f['people'][0]['waiting'])->toBe(0)
        ->and($f['people'][0]['agents'])->toBe(1);
});

it('hides session details of other people but includes company and key', function () {
    $other = member();
    [$device, $t] = pairedDevice($other);
    sendReport($t, [s('uuid-1', ['subagents' => 2, 'name' => 'Letterpress'])]);

    $me = member();
    $f = feed($me);
    $a = $f['agents'][0];
    expect($a)->not->toHaveKey('sessionId')->not->toHaveKey('shortId')
        ->and($a['mine'])->toBeFalse()
        ->and($a['key'])->toBe('a'.Agent::sole()->id)
        ->and($a)->not->toHaveKey('id')
        ->and(json_encode($a))->not->toContain('uuid-1')->not->toContain("\"{$device->id}:")
        ->and($a['subagents'])->toBe(2)
        ->and($a['parked'])->toBeFalse()
        ->and($f['me'])->toBe($me->id)
        ->and($f['people'][0]['company'])->toBe(['slug' => 'initech', 'name' => 'Initech', 'accent' => '#75e6e2']);
});

it('shows session details for my own agents', function () {
    $me = member();
    [, $t] = pairedDevice($me);
    sendReport($t, [s('uuid-9')]);
    expect(feed($me)['agents'][0])->toMatchArray(['mine' => true, 'sessionId' => 'uuid-9', 'shortId' => 'uuid-9']);
});

it('omits gone agents', function () {
    $me = member();
    [, $t] = pairedDevice($me);
    sendReport($t, [s('a'), s('b')]);
    sendReport($t, [s('b')]);
    expect(collect(feed($me)['agents'])->pluck('name')->all())->toBe(['Agent b']);
});

it('orders people by creation', function () {
    $first = User::factory()->withTwoFactor()->create(['created_at' => now()->subDay()]);
    $second = member();
    $f = feed($second);
    expect(collect($f['people'])->pluck('id')->all())->toBe([$first->id, $second->id])
        ->and(collect($f['people'])->pluck('order')->all())->toBe([0, 1]);
});

it('uses a constant number of queries', function () {
    $count = function () {
        \Illuminate\Support\Facades\Cache::flush(); // measure the cold leaderboard query every time
        DB::flushQueryLog();
        DB::enableQueryLog();
        feed(User::first());

        return count(DB::getQueryLog());
    };
    $globex = Company::where('slug', 'globex')->first();

    $u = member();
    [, $t] = pairedDevice($u);
    sendReport($t, [s('a')]);
    $small = $count();

    foreach (range(1, 4) as $i) {
        $p = User::factory()->withTwoFactor()->create(['company_id' => $globex->id]);
        [, $pt] = pairedDevice($p);
        sendReport($pt, [s("x$i"), s("y$i"), s("z$i"), s("d$i", ['state' => 'done'])]);
        [, $pt2] = pairedDevice($p);   // a second Mac reporting Claude usage (tokens and plan)
        app('auth')->forgetGuards();
        test()->withToken($pt2)->postJson('/api/v1/report', ['sessions' => [], 'usage' => [
            'tokensToday' => ['input' => $i, 'output' => 2, 'cacheRead' => 3, 'cacheCreation' => 4, 'date' => now()->toDateString()],
            'plan' => ['fiveHourPct' => 10 * $i, 'fiveHourResetsAt' => now()->addHour()->timestamp, 'sevenDayPct' => 5, 'sevenDayResetsAt' => null, 'observedAt' => now()->timestamp - $i],
        ]])->assertNoContent();
    }
    $f = feed(User::first());
    expect($f['usageOverall']['tokensToday']['input'])->toBe(10)
        ->and(collect($f['people'])->whereNotNull('usage')->count())->toBe(4);
    expect($count())->toBe($small);
});

it('refuses a user without 2FA', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->getJson('/api/v1/office')->assertForbidden();
    $this->actingAs($user)->get('/api/v1/office')->assertRedirect();
});

it('requires login', function () {
    $this->getJson('/api/v1/office')->assertUnauthorized();
});

it('parks and unparks my own agent', function () {
    $me = member();
    [, $t] = pairedDevice($me);
    sendReport($t, [s('a', ['state' => 'waiting'])]);
    $agent = Agent::sole();

    $this->actingAs($me)->postJson("/api/v1/agents/{$agent->id}/park")->assertNoContent();
    expect($agent->fresh()->parked_state)->toBe('waiting');
    $f = feed($me);
    expect($f['agents'][0]['parked'])->toBeTrue()->and($f['people'][0]['waiting'])->toBe(0);

    $this->actingAs($me)->postJson("/api/v1/agents/{$agent->id}/unpark")->assertNoContent();
    expect($agent->fresh()->parked_state)->toBeNull();
    expect(feed($me)['people'][0]['waiting'])->toBe(1);
});

it('404s when parking someone else\'s or a gone agent', function () {
    $owner = member();
    [, $t] = pairedDevice($owner);
    sendReport($t, [s('a'), s('b')]);
    $a = Agent::where('session_id', 'a')->first();

    $this->actingAs(member())->postJson("/api/v1/agents/{$a->id}/park")->assertNotFound();
    $this->actingAs(member())->postJson("/api/v1/agents/{$a->id}/unpark")->assertNotFound();

    sendReport($t, [s('b')]);
    $this->actingAs($owner)->postJson("/api/v1/agents/{$a->id}/park")->assertNotFound();
    expect($a->fresh()->parked_state)->toBeNull();
});

it('wakes a parked agent when its state changes but not when it stays', function () {
    $me = member();
    [, $t] = pairedDevice($me);
    sendReport($t, [s('a', ['state' => 'idle'])]);
    $agent = Agent::sole();
    $this->actingAs($me)->postJson("/api/v1/agents/{$agent->id}/park");

    sendReport($t, [s('a', ['state' => 'idle'])]);
    expect($agent->fresh()->parked_state)->toBe('idle');

    sendReport($t, [s('a', ['state' => 'busy'])]);
    expect($agent->fresh()->parked_state)->toBeNull();
});

it('treats exactly 90 seconds as still fresh', function () {
    $user = member();
    [, $t] = pairedDevice($user);
    $this->freezeSecond();
    sendReport($t, [s('a')]);
    $this->travel(90)->seconds();
    expect(feed($user)['people'][0]['online'])->toBeTrue();
});
