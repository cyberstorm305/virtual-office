<?php

use App\Models\Agent;
use App\Models\TokenDay;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->freezeSecond());

function thrReport(string $token, array $usage, array $sessions = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken($token)->postJson('/api/v1/report', ['sessions' => $sessions, 'usage' => $usage]);
}

function thrDays(?int $userId = null): array
{
    return TokenDay::query()->when($userId, fn ($q) => $q->where('user_id', $userId))->orderBy('date')->get()
        ->map(fn ($r) => substr((string) $r->getRawOriginal('date'), 0, 10))->all();
}

function thrEntry(string $date, int $n = 10): array
{
    return ['date' => $date, 'input' => $n, 'output' => 1, 'cacheRead' => 2, 'cacheCreation' => 3];
}

it('records tokensToday as a token day', function () {
    [$device, $t] = pairedDevice();
    thrReport($t, ['tokensToday' => usageTokens()])->assertNoContent();

    $row = TokenDay::where(['user_id' => $device->user_id, 'machine' => 'name:Mac'])->first();
    expect([$row->input, $row->output, $row->cache_read, $row->cache_creation])->toBe([100, 20, 3000, 400])
        ->and($row->workspace_id)->toBe($device->workspace_id);
});

it('records with the machine key and adopts name rows', function () {
    [$device, $t] = pairedDevice();
    $key = str_repeat('ab', 32);

    thrReport($t, ['tokensToday' => usageTokens()])->assertNoContent();
    expect(TokenDay::where('machine', 'name:Mac')->count())->toBe(1);

    thrReport($t, ['tokensToday' => usageTokens(), 'machineKey' => $key])->assertNoContent();

    expect(TokenDay::where('machine', 'like', 'name:%')->count())->toBe(0)
        ->and(TokenDay::where('user_id', $device->user_id)->pluck('machine')->all())->toBe(["key:$key"]);
});

it('records history entries and drops bad ones', function () {
    [$device, $t] = pairedDevice();
    $d = fn (int $n) => now()->addDays($n)->toDateString();

    thrReport($t, ['history' => [
        thrEntry($d(-3)),
        thrEntry('2026-02-30'),
        ['date' => $d(-2), 'input' => -5, 'output' => 1, 'cacheRead' => 2, 'cacheCreation' => 3],
        ['date' => $d(-4), 'input' => '10', 'output' => 1, 'cacheRead' => 2, 'cacheCreation' => 3],
        thrEntry($d(2)),
        thrEntry($d(1)),
        thrEntry($d(-401)),
        thrEntry($d(-400)),
    ]])->assertNoContent();

    expect(thrDays())->toBe([$d(-400), $d(-3), $d(-2), $d(1)])
        ->and((int) TokenDay::whereDate('date', $d(-2))->value('input'))->toBe(0);
});

it('keeps only the newest 35 history entries', function () {
    [$device, $t] = pairedDevice();
    $entries = [];
    for ($i = 1; $i <= 40; $i++) {
        $entries[] = thrEntry(now()->subDays($i)->toDateString());
    }

    thrReport($t, ['history' => $entries])->assertNoContent();

    $days = thrDays();
    expect($days)->toHaveCount(35)
        ->and($days)->not->toContain(now()->subDays(36)->toDateString())
        ->and($days)->toContain(now()->subDays(35)->toDateString())
        ->and($days)->toContain(now()->subDay()->toDateString());
});

it('never refuses a report for bad history', function () {
    [$device, $t] = pairedDevice();

    thrReport($t, ['history' => 'x'], [s('a')])->assertNoContent();
    thrReport($t, ['history' => [1, 2]], [s('b')])->assertNoContent();
    thrReport($t, ['machineKey' => str_repeat('a', 65)], [s('c')])->assertNoContent();

    expect(Agent::where('device_id', $device->id)->where('session_id', 'c')->count())->toBe(1);
});

it('uses the office timezone for today', function () {
    [$device, $t] = pairedDevice();
    Workspace::whereKey($device->workspace_id)->update(['timezone' => 'Pacific/Auckland']);
    $this->travelTo(Carbon\Carbon::parse('2026-12-01 20:00:00', 'UTC')); // Auckland: 2026-12-02 09:00

    thrReport($t, ['tokensToday' => usageTokens(['date' => '2026-12-03'])])->assertNoContent(); // Auckland tomorrow
    thrReport($t, ['tokensToday' => usageTokens(['date' => '2026-12-04'])])->assertNoContent(); // day after

    expect(thrDays())->toBe(['2026-12-03']);
});

it('stores a report from a device with a 100-character name', function () {
    [$device, $t] = pairedDevice();
    $device->forceFill(['name' => str_repeat('n', 100)])->save();

    thrReport($t, ['tokensToday' => usageTokens()])->assertNoContent();

    expect(TokenDay::where('user_id', $device->user_id)->value('machine'))->toBe('name:'.str_repeat('n', 100));
});
