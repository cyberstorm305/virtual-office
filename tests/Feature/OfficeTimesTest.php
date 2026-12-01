<?php

use App\Models\Agent;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function officeFeed($user): array
{
    app('auth')->forgetGuards();

    return test()->actingAs($user)->getJson('/api/v1/office')->assertOk()->json();
}

it('stamps state_changed_at on create and on a state change, not on a same-state report', function () {
    [, $t] = pairedDevice();
    $this->travelTo(Carbon::parse('2026-11-18 10:00:00'));
    sendReport($t, [s('a')]);
    expect(Agent::sole()->state_changed_at->toDateTimeString())->toBe('2026-11-18 10:00:00');

    $this->travelTo(Carbon::parse('2026-11-18 10:05:00'));
    sendReport($t, [s('a')]);
    expect(Agent::sole()->state_changed_at->toDateTimeString())->toBe('2026-11-18 10:00:00');

    $this->travelTo(Carbon::parse('2026-11-18 10:07:00'));
    sendReport($t, [s('a', ['state' => 'waiting'])]);
    expect(Agent::sole()->state_changed_at->toDateTimeString())->toBe('2026-11-18 10:07:00');

    // working is stored as busy: a busy -> working report is no change
    sendReport($t, [s('a', ['state' => 'busy'])]);
    $this->travelTo(Carbon::parse('2026-11-18 10:09:00'));
    sendReport($t, [s('a', ['state' => 'working'])]);
    expect(Agent::sole()->state_changed_at->toDateTimeString())->toBe('2026-11-18 10:07:00');
});

it('sets done_at when an agent finishes, keeps it while finished and clears it when it leaves done/stopped', function () {
    [, $t] = pairedDevice();
    $this->travelTo(Carbon::parse('2026-11-18 11:00:00'));
    sendReport($t, [s('a')]);
    expect(Agent::sole()->done_at)->toBeNull();

    $this->travelTo(Carbon::parse('2026-11-18 11:10:00'));
    sendReport($t, [s('a', ['state' => 'done'])]);
    expect(Agent::sole()->done_at->toDateTimeString())->toBe('2026-11-18 11:10:00');

    $this->travelTo(Carbon::parse('2026-11-18 11:12:00'));
    sendReport($t, [s('a', ['state' => 'stopped'])]);
    expect(Agent::sole()->done_at->toDateTimeString())->toBe('2026-11-18 11:10:00');

    sendReport($t, [s('a', ['state' => 'busy'])]);
    expect(Agent::sole()->done_at)->toBeNull();
});

it('adds stateSince, startedAt and now to the feed', function () {
    $me = member();
    [, $t] = pairedDevice($me);
    $this->travelTo(Carbon::parse('2026-11-18 12:00:00'));
    sendReport($t, [s('a', ['startedAt' => Carbon::parse('2026-11-18 09:30:00')->getTimestampMs()])]);
    $this->travelTo(Carbon::parse('2026-11-18 12:03:00'));

    $f = officeFeed($me);
    expect($f['now'])->toBe(Carbon::parse('2026-11-18 12:03:00')->getTimestampMs())
        ->and($f['agents'][0]['stateSince'])->toBe(Carbon::parse('2026-11-18 12:00:00')->getTimestampMs())
        ->and($f['agents'][0]['startedAt'])->toBe(Carbon::parse('2026-11-18 09:30:00')->getTimestampMs());
});

it('lists agents finished today (London) in doneToday, newest first, gone ones included', function () {
    $me = member();
    [, $t] = pairedDevice($me);
    $start = Carbon::parse('2026-11-18 08:00:00')->getTimestampMs();
    $this->travelTo(Carbon::parse('2026-11-18 09:00:00'));
    sendReport($t, [s('a', ['startedAt' => $start, 'name' => 'First']), s('b', ['startedAt' => $start, 'name' => 'Second'])]);
    $this->travelTo(Carbon::parse('2026-11-18 10:00:00'));
    sendReport($t, [s('a', ['state' => 'done', 'startedAt' => $start, 'name' => 'First']), s('b', ['startedAt' => $start, 'name' => 'Second'])]);
    $this->travelTo(Carbon::parse('2026-11-18 11:30:00'));
    sendReport($t, [s('a', ['state' => 'done', 'startedAt' => $start, 'name' => 'First']), s('b', ['state' => 'stopped', 'startedAt' => $start, 'name' => 'Second'])]);
    sendReport($t, [s('b', ['state' => 'stopped', 'startedAt' => $start, 'name' => 'Second'])]);   // a is gone now

    $f = officeFeed($me);
    expect($f['doneToday'])->toBe([
        ['ownerId' => $me->id, 'name' => 'Second', 'project' => 'proj', 'durationMs' => 12600000, 'doneAt' => Carbon::parse('2026-11-18 11:30:00')->getTimestampMs()],
        ['ownerId' => $me->id, 'name' => 'First', 'project' => 'proj', 'durationMs' => 7200000, 'doneAt' => Carbon::parse('2026-11-18 10:00:00')->getTimestampMs()],
    ]);
});

it('starts doneToday at midnight Europe/London', function () {
    Workspace::where('slug', 'initech')->update(['timezone' => 'Europe/London']);
    $me = member();
    [, $t] = pairedDevice($me);
    // 2026-07-01 is BST (UTC+1): London midnight is 23:00 UTC the day before.
    sendReport($t, [s('late'), s('early')]);
    $this->travelTo(Carbon::parse('2026-06-30 22:59:59', 'UTC'));
    sendReport($t, [s('late', ['state' => 'done']), s('early')]);
    $this->travelTo(Carbon::parse('2026-06-30 23:00:00', 'UTC'));
    sendReport($t, [s('late', ['state' => 'done']), s('early', ['state' => 'done'])]);

    $this->travelTo(Carbon::parse('2026-07-01 08:00:00', 'UTC'));
    expect(collect(officeFeed($me)['doneToday'])->pluck('name')->all())->toBe(['Agent early']);

    // the next London midnight empties the list
    $this->travelTo(Carbon::parse('2026-07-01 23:00:00', 'UTC'));
    expect(officeFeed($me)['doneToday'])->toBe([]);
});

it('caps doneToday at 50', function () {
    $me = member();
    [, $t] = pairedDevice($me);
    sendReport($t, array_map(fn ($i) => s("d$i"), range(1, 60)));
    sendReport($t, array_map(fn ($i) => s("d$i", ['state' => 'done']), range(1, 60)));
    expect(officeFeed($me)['doneToday'])->toHaveCount(50);
});

it('does not stamp done_at for a session first seen already finished (e.g. right after pairing)', function () {
    $me = member();
    [, $t] = pairedDevice($me);
    sendReport($t, [s('old', ['state' => 'done', 'startedAt' => now()->subDays(3)->getTimestampMs()]), s('new')]);
    sendReport($t, [s('old', ['state' => 'stopped']), s('new')]);
    expect(Agent::where('session_id', 'old')->sole()->done_at)->toBeNull()
        ->and(officeFeed($me)['doneToday'])->toBe([]);

    sendReport($t, [s('old', ['state' => 'stopped']), s('new', ['state' => 'done'])]);
    expect(Agent::where('session_id', 'new')->sole()->done_at)->not->toBeNull()
        ->and(collect(officeFeed($me)['doneToday'])->pluck('name')->all())->toBe(['Agent new']);
});
