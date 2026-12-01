<?php

use App\Models\TokenDay;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\TokenHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function counts(int $i, int $o = 0, int $r = 0, int $c = 0): array
{
    return ['input' => $i, 'output' => $o, 'cacheRead' => $r, 'cacheCreation' => $c];
}

function day(int $userId, string $machine, string $date): ?TokenDay
{
    return TokenDay::where(['user_id' => $userId, 'machine' => $machine])->whereDate('date', $date)->first();
}

it('keeps the larger value per field', function () {
    $u = member();
    DB::transaction(function () use ($u) {
        TokenHistory::record($u->id, 'key:a', '2026-11-30', counts(10, 5, 100, 1));
        TokenHistory::record($u->id, 'key:a', '2026-11-30', counts(8, 7, 90, 2));
    });

    $row = day($u->id, 'key:a', '2026-11-30');
    expect([$row->input, $row->output, $row->cache_read, $row->cache_creation])->toBe([10, 7, 100, 2]);
});

it('is idempotent', function () {
    $u = member();
    DB::transaction(function () use ($u) {
        TokenHistory::record($u->id, 'key:a', '2026-11-30', counts(10, 5, 100, 1));
        TokenHistory::record($u->id, 'key:a', '2026-11-30', counts(10, 5, 100, 1));
    });

    expect(TokenDay::count())->toBe(1);
    $row = TokenDay::first();
    expect([$row->input, $row->output, $row->cache_read, $row->cache_creation])->toBe([10, 5, 100, 1])
        ->and($row->workspace_id)->toBe($u->workspace_id);
});

it('merges name rows into key rows without double counting', function () {
    $u = member();
    DB::transaction(function () use ($u) {
        TokenHistory::record($u->id, 'name:Mac', '2026-11-30', counts(10));
        TokenHistory::record($u->id, 'key:abc', '2026-11-30', counts(12));
        TokenHistory::record($u->id, 'name:Mac', '2026-11-29', counts(5));
        TokenHistory::adoptNameRows($u->id, 'Mac', 'key:abc');
    });

    expect(day($u->id, 'key:abc', '2026-11-30')->input)->toBe(12)
        ->and(day($u->id, 'key:abc', '2026-11-29')->input)->toBe(5)
        ->and(TokenDay::where('machine', 'like', 'name:%')->count())->toBe(0)
        ->and(TokenDay::count())->toBe(2);
});

it('removes history with the user but keeps it when a device is deleted', function () {
    [$device, $token] = pairedDevice();
    $u = $device->user;
    $other = member();
    TokenHistory::record($u->id, TokenHistory::machineFor($device, null), '2026-11-30', counts(1));
    TokenHistory::record($other->id, 'key:z', '2026-11-30', counts(2));

    $device->delete();
    expect(TokenDay::where('user_id', $u->id)->count())->toBe(1);

    $u->delete();
    expect(TokenDay::where('user_id', $u->id)->count())->toBe(0)
        ->and(TokenDay::where('user_id', $other->id)->count())->toBe(1);
});

it('builds machine names', function () {
    [$device] = pairedDevice();

    expect(TokenHistory::machineFor($device, 'abc'))->toBe('key:abc')
        ->and(TokenHistory::machineFor($device, null))->toBe('name:Mac');
});

it('isolates workspaces', function () {
    $u = member();
    TokenHistory::record($u->id, 'key:a', '2026-11-30', counts(1));

    $ws = Workspace::forceCreate(['name' => 'Acme', 'slug' => 'acme']);
    $acme = User::factory()->withTwoFactor()->create(['workspace_id' => $ws->id]);
    TokenHistory::record($acme->id, 'key:a', '2026-11-30', counts(99));

    expect(TokenDay::count())->toBe(1);
    $current = app(CurrentWorkspace::class);
    $current->set($ws->id);
    expect(TokenDay::count())->toBe(1)->and(TokenDay::first()->input)->toBe(99);
});
