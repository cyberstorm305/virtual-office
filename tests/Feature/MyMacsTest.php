<?php

use App\Models\Agent;
use App\Models\Device;
use App\Support\AvatarLook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;

uses(RefreshDatabase::class);

it('lists only my Macs with last-seen and online', function () {
    $me = member();
    [$mine] = pairedDevice($me);
    $mine->forceFill(['name' => 'Studio Mac', 'last_seen_at' => now()->subMinutes(3)])->save();
    $idle = new Device(['name' => 'Laptop']);
    $idle->user_id = $me->id;
    $idle->save();
    [$theirs] = pairedDevice();
    $theirs->forceFill(['name' => 'Their Mac'])->save();

    $this->actingAs($me)->get('/settings/macs')->assertOk()
        ->assertSee('Studio Mac')->assertSee('last seen 3 minutes ago')
        ->assertSee('Laptop')->assertSee('never seen')
        ->assertDontSee('Their Mac')->assertDontSee('data-online', false)
        ->assertSee('Connect another Mac')->assertSee('href="'.url('/connect').'"', false);

    $mine->forceFill(['last_seen_at' => now()])->save();
    $this->get('/settings/macs')->assertSee('data-online', false);
});

it('revokes my own Mac with its tokens and agents', function () {
    $me = member();
    [$device] = pairedDevice($me);
    Agent::unguard();
    Agent::create(['device_id' => $device->id, 'user_id' => $me->id, 'session_id' => 'x', 'short_id' => 'x', 'name' => 'A', 'kind' => 'background', 'state' => 'busy', 'desk_slot' => 0, 'first_seen_at' => now()]);
    Agent::reguard();

    $this->actingAs($me)->delete("/settings/macs/{$device->id}")->assertRedirect('/settings/macs');
    expect(Device::count())->toBe(0)->and(Agent::count())->toBe(0)
        ->and(PersonalAccessToken::count())->toBe(0);
});

it('404s when revoking someone else\'s Mac', function () {
    [$theirs] = pairedDevice();
    $this->actingAs(member())->delete("/settings/macs/{$theirs->id}")->assertNotFound();
    expect(Device::count())->toBe(1);
});

it('shows the nav, with the admin pages only for admins', function () {
    $this->actingAs(member())->get('/settings/macs')->assertSee('My avatar')->assertSee('Log out')->assertDontSee('>People<', false)->assertDontSee('>Office settings<', false);
    $admin = member();
    $admin->forceFill(['is_admin' => true])->save();
    $this->actingAs($admin)->get('/settings/macs')->assertSee('>People<', false)->assertSee('>Office settings<', false);
});

it('validates and saves my avatar, dropping unknown keys', function () {
    $me = member();
    $this->actingAs($me)->get('/settings/avatar')->assertOk();

    $res = $this->putJson('/settings/avatar', ['skin' => '#c98e64', 'hairStyle' => 3, 'hat' => true, 'evil' => 'x'])->assertOk();
    expect($me->fresh()->avatar)->toBe(array_merge(AvatarLook::DEFAULT, ['skin' => '#c98e64', 'hairStyle' => 3, 'hat' => true]))
        ->and($res->json('avatar'))->not->toHaveKey('evil');
});

it('rejects bad avatar values with 422', function (array $bad) {
    $me = member();
    $this->actingAs($me)->putJson('/settings/avatar', $bad)->assertStatus(422);
    expect($me->fresh()->avatar)->toBeNull();
})->with([
    [['skin' => '#000000']],
    [['hairStyle' => 9]],
    [['hairStyle' => '1']],
    [['hairStyle' => true]],
    [['glasses' => 'yes']],
    [['top' => ['#19a09b']]],
]);

it('puts the avatar in the office feed', function () {
    $me = member();
    $this->actingAs($me)->putJson('/settings/avatar', ['hairStyle' => 4])->assertOk();
    $people = $this->getJson('/api/v1/office')->json('people');
    expect($people[0]['avatar']['hairStyle'])->toBe(4);
    $other = member();
    app('auth')->forgetGuards();
    expect($this->actingAs($other)->getJson('/api/v1/office')->json('people')[1]['avatar'])->toBeNull();
});

it('renders avatar page inline scripts that parse as valid JavaScript', function () {
    $node = trim((string) shell_exec('command -v node 2>/dev/null'));
    if ($node === '') {
        $this->markTestSkipped('node is not on PATH.');
    }
    $html = $this->actingAs(member())->get('/settings/avatar')->assertOk()->getContent();
    preg_match_all('/<script(?![^>]*\bsrc=)([^>]*)>(.*?)<\/script>/s', $html, $m);
    expect($m[2])->not->toBeEmpty();
    foreach ($m[2] as $i => $body) {
        if (str_contains($m[1][$i], 'importmap')) {   // the 3D preview's import map is JSON, not JavaScript
            expect(json_decode($body, true))->toHaveKey('imports');

            continue;
        }
        $file = sys_get_temp_dir().'/avatar-inline-'.$i.'-'.uniqid().'.js';
        file_put_contents($file, $body);
        exec(escapeshellarg($node).' --check '.escapeshellarg($file).' 2>&1', $out, $code);
        unlink($file);
        expect($code)->toBe(0, implode("\n", $out));
    }
});

it('refuses empty, non-object and non-JSON avatar bodies without saving', function () {
    $me = member();
    $me->forceFill(['avatar' => array_merge(AvatarLook::DEFAULT, ['hairStyle' => 2])])->save();
    $this->actingAs($me);

    $this->putJson('/settings/avatar', [])->assertStatus(422);
    $this->putJson('/settings/avatar', ['evil' => 'x'])->assertStatus(422);
    $this->putJson('/settings/avatar', ['a', 'b'])->assertStatus(422);
    $this->put('/settings/avatar', ['hairStyle' => '1'])->assertStatus(415);
    $this->put('/settings/avatar')->assertStatus(415);

    expect($me->fresh()->avatar['hairStyle'])->toBe(2);
});

it('says how to remove the Claude usage hook', function () {
    $this->actingAs(member())->get('/settings/macs')->assertOk()
        ->assertSee('To remove the Claude usage hook')
        ->assertSee('UNDO-statusline.txt');
});
