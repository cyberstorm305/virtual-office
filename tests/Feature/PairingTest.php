<?php

use App\Models\Device;
use App\Models\PairingCode;
use App\Models\User;
use App\Support\PairingCodes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

uses(RefreshDatabase::class);

it('generates the documented format and stores only a hash', function () {
    $user = member();
    $code = PairingCodes::generate($user);

    expect($code)->toMatch('/^VO-[ABCDEFGHJKLMNPQRSTUVWXYZ2-9]{4}-[ABCDEFGHJKLMNPQRSTUVWXYZ2-9]{4}$/');
    expect(PairingCode::first()->code_hash)->toBe(hash('sha256', $code))->not->toContain('VO-');
});

it('pairs once', function () {
    $user = member();
    $code = PairingCodes::generate($user);
    $this->postJson('/api/v1/pair', ['code' => strtolower($code), 'device_name' => 'Sam MBP'])
        ->assertCreated()->assertJsonStructure(['token', 'device_id']);
    $this->postJson('/api/v1/pair', ['code' => $code, 'device_name' => 'again'])
        ->assertStatus(422)->assertJsonPath('message', 'That code has already been used. Make a new one on the Connect page.');

    $device = Device::sole();
    expect($device->user_id)->toBe($user->id)->and($device->tokens()->first()->abilities)->toBe(['report']);
});

it('issues a token that belongs to the device', function () {
    $code = PairingCodes::generate(member());
    $res = $this->postJson('/api/v1/pair', ['code' => $code, 'device_name' => 'Mac'])->assertCreated();
    $token = PersonalAccessToken::findToken($res->json('token'));

    expect($token->tokenable)->toBeInstanceOf(Device::class)->and($token->tokenable->id)->toBe($res->json('device_id'));
});

it('replaces the user\'s device of the same name, revoking the old token', function () {
    $user = member();
    $first = $this->postJson('/api/v1/pair', ['code' => PairingCodes::generate($user), 'device_name' => 'Mac'])->assertCreated();
    $second = $this->postJson('/api/v1/pair', ['code' => PairingCodes::generate($user), 'device_name' => 'Mac'])->assertCreated();
    $this->postJson('/api/v1/pair', ['code' => PairingCodes::generate($user), 'device_name' => 'Other Mac'])->assertCreated();

    expect(Device::where('name', 'Mac')->count())->toBe(1)->and(Device::count())->toBe(2)
        ->and(Device::where('name', 'Mac')->value('id'))->toBe($second->json('device_id'));

    app('auth')->forgetGuards();
    $this->withToken($first->json('token'))->postJson('/api/v1/report', ['sessions' => []])->assertStatus(401);
    app('auth')->forgetGuards();
    $this->withToken($second->json('token'))->postJson('/api/v1/report', ['sessions' => []])->assertNoContent();
});

it('rejects expired codes', function () {
    $code = PairingCodes::generate(member());
    $this->travel(16)->minutes();
    $this->postJson('/api/v1/pair', ['code' => $code, 'device_name' => 'x'])
        ->assertStatus(422)->assertJsonPath('message', 'That code has expired. Make a new one on the Connect page.');
    expect(Device::count())->toBe(0);
});

it('rejects unknown and malformed codes and validates the device name', function () {
    $msg = "That code isn't valid. Check it on the Connect page.";
    $this->postJson('/api/v1/pair', ['code' => 'RVO-AAAA-BBBB', 'device_name' => 'x'])->assertStatus(422)->assertJsonPath('message', $msg);
    $this->postJson('/api/v1/pair', ['code' => 'nope', 'device_name' => 'x'])->assertStatus(422)->assertJsonPath('message', $msg);
    $this->postJson('/api/v1/pair', ['code' => PairingCodes::generate(member())])->assertStatus(422)->assertJsonValidationErrors('device_name');
    $this->postJson('/api/v1/pair', ['code' => PairingCodes::generate(member()), 'device_name' => str_repeat('a', 101)])->assertStatus(422)->assertJsonValidationErrors('device_name');
});

it('throttles pairing to 10 per minute per IP', function () {
    for ($i = 0; $i < 10; $i++) {
        $this->postJson('/api/v1/pair', ['code' => 'nope', 'device_name' => 'x'])->assertStatus(422);
    }
    $this->postJson('/api/v1/pair', ['code' => 'nope', 'device_name' => 'x'])->assertStatus(429);
});

it('invalidates earlier unused codes when issuing a new one', function () {
    $user = member();
    $first = PairingCodes::generate($user);
    $second = PairingCodes::generate($user);

    $this->postJson('/api/v1/pair', ['code' => $first, 'device_name' => 'x'])->assertStatus(422);
    $this->postJson('/api/v1/pair', ['code' => $second, 'device_name' => 'x'])->assertCreated();
});

it('serves the connect endpoints to signed-in users only', function () {
    $this->get('/connect')->assertRedirect('/login');
    $this->postJson('/connect/code')->assertUnauthorized();

    $user = member();
    $this->actingAs($user);
    $this->get('/connect')->assertOk();
    $code = $this->postJson('/connect/code')->assertOk()->json('code');
    expect(PairingCodes::normalise($code))->toBe($code);

    $this->getJson('/connect/status')->assertOk()->assertExactJson(['connected' => false]);
    $device = new Device(['name' => 'Mac']);
    $device->user_id = $user->id;
    $device->save();
    $this->getJson('/connect/status')->assertExactJson(['connected' => false]);
    $device->forceFill(['last_seen_at' => now()])->save();
    $this->getJson('/connect/status')->assertExactJson(['connected' => true]);
});

it('requires 2FA for the connect page', function () {
    $this->actingAs(User::factory()->create());
    $this->get('/connect')->assertRedirect();
});

it('removing a person deletes their devices and the devices tokens', function () {
    $admin = User::factory()->withTwoFactor()->create();
    $admin->forceFill(['is_admin' => true])->save();
    $person = member();
    $device = pairedDevice($person)[0];
    expect(DB::table('personal_access_tokens')->count())->toBe(1);

    $this->actingAs($admin)->delete("/admin/people/{$person->id}")->assertRedirect();

    expect(Device::count())->toBe(0)->and(DB::table('personal_access_tokens')->count())->toBe(0);
});

it('lets an admin revoke a device and deletes its tokens', function () {
    $admin = User::factory()->withTwoFactor()->create();
    $admin->forceFill(['is_admin' => true])->save();
    $person = member();
    $device = pairedDevice($person)[0];

    $this->actingAs($admin)->get('/admin/people')->assertOk()->assertSee('Mac')->assertSee('never')->assertSee('Revoke');
    $this->delete("/admin/devices/{$device->id}")->assertRedirect();

    expect(Device::count())->toBe(0)->and(DB::table('personal_access_tokens')->count())->toBe(0);
    expect(User::find($person->id))->not->toBeNull();
});

it('forbids non-admins from revoking devices', function () {
    $person = member();
    $device = pairedDevice($person)[0];

    $this->actingAs($person)->delete("/admin/devices/{$device->id}")->assertForbidden();
    expect(Device::count())->toBe(1);
});

it('renders connect page inline scripts that parse as valid JavaScript', function () {
    $node = trim((string) shell_exec('command -v node 2>/dev/null'));
    if ($node === '') {
        $this->markTestSkipped('node is not on PATH; cannot syntax-check inline scripts.');
    }

    $html = $this->actingAs(member())->get('/connect')->assertOk()->getContent();
    preg_match_all('/<script(?![^>]*\bsrc=)[^>]*>(.*?)<\/script>/s', $html, $m);
    expect($m[1])->not->toBeEmpty();

    foreach ($m[1] as $i => $body) {
        $file = sys_get_temp_dir()."/connect-inline-{$i}-".uniqid().'.js';
        file_put_contents($file, $body);
        exec(escapeshellarg($node).' --check '.escapeshellarg($file).' 2>&1', $out, $code);
        unlink($file);
        expect($code)->toBe(0, implode("\n", $out));
    }
});

it('still pairs when someone types the code with the old RVO- prefix', function () {
    $code = PairingCodes::generate(member());
    $old = 'RVO-'.substr($code, 3);
    $this->postJson('/api/v1/pair', ['code' => $old, 'device_name' => 'Old habit'])->assertCreated();
});
