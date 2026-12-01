<?php

use App\Models\Agent;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function slots(): array
{
    return Agent::orderBy('session_id')->pluck('desk_slot', 'session_id')->all();
}

it('creates agents and gives each a desk', function () {
    [, $t] = pairedDevice();
    sendReport($t, [s('a'), s('b')])->assertNoContent();
    expect(Agent::orderBy('desk_slot')->pluck('desk_slot')->all())->toBe([0, 1]);
});

it('keeps desks stable across reports', function () {
    [, $t] = pairedDevice();
    sendReport($t, [s('a'), s('b')]);
    $before = slots();
    sendReport($t, [s('b'), s('a')]);
    expect(slots())->toBe($before)->and(Agent::count())->toBe(2);
});

it('marks missing agents gone and frees their desk for newcomers', function () {
    [, $t] = pairedDevice();
    sendReport($t, [s('a'), s('b')]);
    sendReport($t, [s('b')]);
    sendReport($t, [s('b'), s('c')]);
    expect(Agent::where('session_id', 'a')->value('gone_at'))->not->toBeNull()
        ->and(Agent::where('session_id', 'c')->value('desk_slot'))->toBe(0);
});

it('gives a returning session its old desk when free', function () {
    [, $t] = pairedDevice();
    sendReport($t, [s('a'), s('b')]);
    sendReport($t, [s('b')]);
    sendReport($t, [s('a'), s('b')]);
    expect(Agent::where('session_id', 'a')->first())->desk_slot->toBe(0)->gone_at->toBeNull();
});

it('gives a returning session the lowest free desk when its old one was taken', function () {
    [, $t] = pairedDevice();
    sendReport($t, [s('a'), s('b')]);
    sendReport($t, [s('b'), s('c')]);          // c takes a's desk 0
    sendReport($t, [s('a'), s('b'), s('c')]);  // a is back: 0 taken, 1 taken -> 2
    expect(slots())->toBe(['a' => 2, 'b' => 1, 'c' => 0]);
});

it('shares one pod across all of a persons devices', function () {
    $user = member();
    [, $t1] = pairedDevice($user);
    [, $t2] = pairedDevice($user);
    sendReport($t1, [s('a')]);
    sendReport($t2, [s('x')]);
    expect(slots())->toBe(['a' => 0, 'x' => 1]);
    [, $other] = pairedDevice();
    sendReport($other, [s('o')]);
    expect(Agent::where('session_id', 'o')->value('desk_slot'))->toBe(0);
});

it('does not touch another devices agents', function () {
    $user = member();
    [, $t1] = pairedDevice($user);
    [, $t2] = pairedDevice($user);
    sendReport($t1, [s('a')]);
    sendReport($t2, []);
    expect(Agent::where('session_id', 'a')->value('gone_at'))->toBeNull();
});

it('stores only allowed fields', function () {
    [, $t] = pairedDevice();
    sendReport($t, [s('a') + ['cwd' => '/Users/x/Sites/secret', 'pid' => 123]]);
    expect(Agent::first()->getAttributes())->not->toHaveKeys(['cwd', 'pid']);
});

it('stores working as busy, subagents and started_at', function () {
    [, $t] = pairedDevice();
    sendReport($t, [s('a', ['state' => 'working', 'subagents' => 3, 'startedAt' => 1763460000000])]);
    $a = Agent::first();
    expect($a->state)->toBe('busy')->and($a->subagents)->toBe(3)
        ->and($a->short_id)->toBe('a')
        ->and($a->started_at->getTimestamp())->toBe(1763460000);
});

it('defaults subagents to 0 and accepts null startedAt and id', function () {
    [, $t] = pairedDevice();
    $row = s('a', ['startedAt' => null, 'id' => null]);
    unset($row['subagents']);
    sendReport($t, [$row])->assertNoContent();
    expect(Agent::first())->subagents->toBe(0)->started_at->toBeNull()->short_id->toBeNull();
});

it('rejects invalid payloads', function (array $over) {
    [, $t] = pairedDevice();
    sendReport($t, [s('a', $over)])->assertStatus(422);
    expect(Agent::count())->toBe(0);
})->with([
    'subagents 51' => [['subagents' => 51]],
    'bad state' => [['state' => 'sleeping']],
    'long sessionId' => [['sessionId' => str_repeat('x', 101)]],
]);

it('clamps odd optional fields instead of refusing the report', function () {
    [, $t] = pairedDevice();
    $noKind = s('nokind');
    unset($noKind['kind']);
    sendReport($t, [
        s('cloud', ['kind' => 'cloud']),
        $noKind,
        s('long', ['name' => str_repeat('é', 250), 'project' => str_repeat('p', 150), 'id' => str_repeat('i', 40)]),
        s('notstring', ['name' => 7, 'project' => ['x'], 'id' => 12]),
    ])->assertNoContent();

    $a = Agent::pluck('kind', 'session_id')->all();
    expect($a['cloud'])->toBe('interactive')->and($a['nokind'])->toBe('interactive');
    $long = Agent::where('session_id', 'long')->first();
    expect($long->name)->toBe(str_repeat('é', 200))
        ->and($long->project)->toBe(str_repeat('p', 120))
        ->and($long->short_id)->toBe(str_repeat('i', 32));
    $odd = Agent::where('session_id', 'notstring')->first();
    expect($odd->name)->toBe('Untitled session')->and($odd->project)->toBeNull()->and($odd->short_id)->toBeNull();
});

it('stores an out-of-range or odd startedAt as null', function (mixed $at, ?int $stored) {
    [, $t] = pairedDevice();
    sendReport($t, [s('a', ['startedAt' => $at])])->assertNoContent();
    expect(Agent::first()->started_at?->getTimestamp())->toBe($stored);
})->with([
    'string' => ['yesterday', null],
    'zero' => [0, null],
    'negative' => [-5, null],
    'year 3000' => [32503680000000, null],
    'just past 2038' => [2147483647001, null],
    'bool' => [true, null],
    'float' => [1763460000123.7, 1763460000],
    'last allowed' => [2147483647000, 2147483647],
]);

it('rejects duplicate session ids and a missing sessions key', function () {
    [, $t] = pairedDevice();
    sendReport($t, [s('a'), s('a')])->assertStatus(422);
    $this->withToken($t)->postJson('/api/v1/report', [])->assertStatus(422);
});

it('rejects more than 200 sessions', function () {
    [, $t] = pairedDevice();
    sendReport($t, array_map(fn ($i) => s((string) $i), range(1, 201)))->assertStatus(422);
    sendReport($t, array_map(fn ($i) => s((string) $i), range(1, 200)))->assertNoContent();
});

it('rejects missing, invalid, revoked tokens (401) and wrong ability (403)', function () {
    [$device, $t] = pairedDevice();
    $this->postJson('/api/v1/report', ['sessions' => []])->assertUnauthorized();
    sendReport('nope', [])->assertUnauthorized();

    $wrong = $device->createToken('other', ['read'])->plainTextToken;
    sendReport($wrong, [])->assertForbidden();

    $device->tokens()->delete();
    sendReport($t, [])->assertUnauthorized();
});

it('updates last_seen_at', function () {
    [$device, $t] = pairedDevice();
    expect($device->last_seen_at)->toBeNull();
    sendReport($t, []);
    expect($device->fresh()->last_seen_at)->not->toBeNull();
});

it('limits to 60 reports a minute per device', function () {
    [, $t1] = pairedDevice();
    [, $t2] = pairedDevice();
    foreach (range(1, 60) as $_) {
        sendReport($t1, [])->assertNoContent();
    }
    sendReport($t1, [])->assertStatus(429);
    sendReport($t2, [])->assertNoContent();
});

it('deletes a persons agents when the person is removed', function () {
    $admin = User::factory()->withTwoFactor()->create();
    $admin->is_admin = true;
    $admin->save();
    $user = member();
    [$device, $t] = pairedDevice($user);
    sendReport($t, [s('a')]);
    expect(Agent::count())->toBe(1);

    $this->actingAs($admin)->delete("/admin/people/{$user->id}");

    expect(User::find($user->id))->toBeNull()->and(Agent::count())->toBe(0)->and(Device::count())->toBe(0);
});

it('deletes a devices agents when an admin revokes it', function () {
    $admin = User::factory()->withTwoFactor()->create();
    $admin->is_admin = true;
    $admin->save();
    $user = member();
    [$d1, $t1] = pairedDevice($user);
    [, $t2] = pairedDevice($user);
    sendReport($t1, [s('a')]);
    sendReport($t2, [s('b')]);

    $this->actingAs($admin)->delete("/admin/devices/{$d1->id}");

    expect(Agent::pluck('session_id')->all())->toBe(['b']);
});

it('lets a returning session reclaim its desk before newcomers', function () {
    [, $t] = pairedDevice();
    sendReport($t, [s('a'), s('b')]);
    sendReport($t, [s('b')]);
    sendReport($t, [s('c'), s('a'), s('b')]);
    expect(slots())->toBe(['a' => 0, 'b' => 1, 'c' => 2]);
});

it('handles numeric session ids', function () {
    [, $t] = pairedDevice();
    sendReport($t, [s('123'), s('456')])->assertNoContent();
    sendReport($t, [s('456')])->assertNoContent();
    sendReport($t, [s('123'), s('456')])->assertNoContent();
    expect(Agent::count())->toBe(2)
        ->and(Agent::where('session_id', '123')->first())->desk_slot->toBe(0)->gone_at->toBeNull();
});

it('stores a missing or empty name as Untitled session', function () {
    [, $t] = pairedDevice();
    $noName = s('b');
    unset($noName['name']);
    sendReport($t, [s('a', ['name' => '']), $noName, s('c', ['name' => null])])->assertNoContent();
    expect(Agent::pluck('name')->unique()->all())->toBe(['Untitled session']);
});

it('uses a bounded number of queries regardless of session count', function () {
    $count = function (int $n) {
        [, $t] = pairedDevice();
        sendReport($t, array_map(fn ($i) => s("w$n-$i"), range(1, $n)));
        // Eloquent skips the device's last_seen_at update when the timestamp is unchanged
        // (same second as the warm-up report), so move the clock to make that write deterministic.
        $this->travel(5)->seconds();
        DB::flushQueryLog();
        DB::enableQueryLog();
        sendReport($t, array_map(fn ($i) => s("w$n-$i"), range(1, $n)))->assertNoContent();

        // Sanctum touches the token's last_used_at only when the stamp is stale, so that
        // update appears on some runs only. Count the report's own SQL, not the auth bookkeeping.
        return collect(DB::getQueryLog())
            ->reject(fn ($q) => str_contains($q['query'], 'personal_access_tokens'))
            ->count();
    };
    $small = $count(10);
    $large = $count(200);
    expect($large)->toBe($small)->and($large)->toBeLessThan(20);
});
