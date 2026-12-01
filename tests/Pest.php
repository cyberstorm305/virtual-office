<?php

use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

function member(): User
{
    return User::factory()->withTwoFactor()->create();
}

/** A device (for the given user, else a new 2FA user) with a `report` token: [Device, plainTextToken]. */
function pairedDevice(?User $user = null): array
{
    $user ??= member();
    $device = new Device(['name' => 'Mac']);
    $device->user_id = $user->id;
    $device->workspace_id = $user->workspace_id;
    $device->save();

    return [$device, $device->createToken('helper', ['report'])->plainTextToken];
}

/** A valid helper session payload. */
function s(string $id, array $over = []): array
{
    return array_merge([
        'sessionId' => $id,
        'id' => substr($id, 0, 8),
        'name' => "Agent $id",
        'kind' => 'background',
        'state' => 'busy',
        'project' => 'proj',
        'startedAt' => 1763460000000,
        'subagents' => 0,
    ], $over);
}

/** POST a full snapshot as the helper would. */
function sendReport(string $token, array $sessions): TestResponse
{
    app('auth')->forgetGuards(); // the sanctum guard caches its user across requests within a test

    return test()->withToken($token)->postJson('/api/v1/report', ['sessions' => $sessions]);
}
