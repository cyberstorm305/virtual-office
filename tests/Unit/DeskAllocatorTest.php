<?php

use App\Models\Agent;
use App\Models\Device;
use App\Support\DeskAllocator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function agentFor(Device $d, string $sid, int $slot, bool $gone = false): Agent
{
    return Agent::create([
        'device_id' => $d->id, 'user_id' => $d->user_id, 'session_id' => $sid, 'name' => $sid,
        'kind' => 'background', 'state' => 'busy', 'desk_slot' => $slot,
        'first_seen_at' => now(), 'gone_at' => $gone ? now() : null,
    ]);
}

it('returns the lowest free slot', function () {
    [$d] = pairedDevice();
    agentFor($d, 'a', 0);
    agentFor($d, 'b', 2);
    $new = new Agent(['device_id' => $d->id, 'user_id' => $d->user_id]);
    expect(DeskAllocator::slotFor($new))->toBe(1);
});

it('ignores gone agents and other people', function () {
    [$d] = pairedDevice();
    [$other] = pairedDevice();
    agentFor($d, 'a', 0, gone: true);
    agentFor($other, 'o', 0);
    expect(DeskAllocator::slotFor(new Agent(['user_id' => $d->user_id])))->toBe(0);
});

it('counts all of the persons devices', function () {
    [$d1] = pairedDevice();
    [$d2] = pairedDevice($d1->user);
    agentFor($d1, 'a', 0);
    expect(DeskAllocator::slotFor(new Agent(['user_id' => $d2->user_id])))->toBe(1);
});

it('keeps an existing free slot, and moves if it is taken', function () {
    [$d] = pairedDevice();
    $a = agentFor($d, 'a', 5, gone: true);
    expect(DeskAllocator::slotFor($a))->toBe(5);

    agentFor($d, 'b', 5);
    expect(DeskAllocator::slotFor($a))->toBe(0);
});

it('does not count the agent itself', function () {
    [$d] = pairedDevice();
    $a = agentFor($d, 'a', 3);
    expect(DeskAllocator::slotFor($a))->toBe(3);
});

it('pick keeps a free preferred slot', fn () => expect(DeskAllocator::pick(4, [0, 1]))->toBe(4));
it('pick moves off a taken preferred slot to the lowest free', fn () => expect(DeskAllocator::pick(1, [0, 1, 3]))->toBe(2));
it('pick with no preference takes the lowest free', function () {
    expect(DeskAllocator::pick(null, []))->toBe(0)
        ->and(DeskAllocator::pick(null, [0, 2]))->toBe(1);
});
