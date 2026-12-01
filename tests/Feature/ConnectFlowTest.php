<?php

use App\Models\Device;
use App\Models\PairingCode;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('sends a 2FA user with no devices from the office to connect', function () {
    $this->actingAs(member())->get('/')->assertRedirect('/connect');
});

it('lets a user with a device into the office', function () {
    $user = member();
    pairedDevice($user);
    $this->actingAs($user)->get('/')->assertOk();
});

it('lets someone without a Mac just look around, and remembers it for the session', function () {
    $user = member();
    $this->actingAs($user)->get('/connect')->assertOk()
        ->assertSee('Just look around for now')
        ->assertSee('href="'.e(route('office', ['look' => 1])).'"', false);

    $this->get('/?look=1')->assertOk()->assertSee('3D office: Leads', false);
    $this->get('/')->assertOk(); // a reload without ?look=1 doesn't bounce
});

it('still bounces to connect without look=1 in a new session', function () {
    $this->actingAs(member())->get('/?look=0')->assertRedirect('/connect');
    $this->get('/')->assertRedirect('/connect');
});

it('shows the same code to a second tab and a new one only on request', function () {
    $user = member();
    $this->actingAs($user);
    $first = $this->postJson('/connect/code')->assertOk()->json();
    expect($first['code'])->toMatch('/^VO-[A-Z2-9]{4}-[A-Z2-9]{4}$/')
        ->and($first['expiresIn'])->toBeGreaterThan(14 * 60)->toBeLessThanOrEqual(15 * 60);

    $this->travel(5)->minutes();
    $again = $this->postJson('/connect/code')->assertOk()->json();
    expect($again['code'])->toBe($first['code'])
        ->and($again['expiresIn'])->toBeLessThanOrEqual(10 * 60);

    $fresh = $this->postJson('/connect/code', ['fresh' => true])->assertOk()->json('code');
    expect($fresh)->not->toBe($first['code'])
        ->and(PairingCode::where('user_id', $user->id)->whereNull('used_at')->count())->toBe(1);
    expect($this->postJson('/connect/code')->json('code'))->toBe($fresh);
});

it('issues a new code once the kept one is used or expired', function () {
    $user = member();
    $this->actingAs($user);
    $code = $this->postJson('/connect/code')->json('code');
    $this->postJson('/api/v1/pair', ['code' => $code, 'device_name' => 'Mac'])->assertCreated();
    $next = $this->postJson('/connect/code')->json('code');
    expect($next)->not->toBe($code);

    $this->travel(16)->minutes();
    expect($this->postJson('/connect/code')->json('code'))->not->toBe($next);
});

it('shows the connect page with download, code step and welcome', function () {
    $user = member();
    $this->actingAs($user)->get('/connect')->assertOk()
        ->assertSee('Welcome to '.config('app.name').', '.$user->name)
        ->assertSee('Download for Mac')
        ->assertSee('/download/helper.zip')
        ->assertSee('Run it and paste this code')
        ->assertSee('bash install.sh')
        ->assertSee('That code has expired');
});

it('escapes the name on the connect page', function () {
    $user = member();
    $user->forceFill(['name' => '<script>alert(1)</script>'])->save();
    $this->actingAs($user)->get('/connect')->assertOk()->assertDontSee('<script>alert(1)</script>', false);
});

it('only reports connected for a device created after the current code that has reported', function () {
    $user = member();
    $old = new Device(['name' => 'Old Mac']);
    $old->user_id = $user->id;
    $old->save();
    $old->forceFill(['last_seen_at' => now()])->save();

    $this->actingAs($user);
    $this->getJson('/connect/status')->assertExactJson(['connected' => false]); // no code yet

    $this->travel(5)->minutes();
    $this->postJson('/connect/code')->assertOk();
    $this->travel(30)->seconds();
    $old->forceFill(['last_seen_at' => now()])->save(); // old Mac heartbeats after the code
    $this->getJson('/connect/status')->assertExactJson(['connected' => false]);

    $new = new Device(['name' => 'New Mac']);
    $new->user_id = $user->id;
    $new->save(); // paired, not yet reported
    $this->getJson('/connect/status')->assertExactJson(['connected' => false]);

    $new->forceFill(['last_seen_at' => now()])->save(); // first report
    $this->getJson('/connect/status')->assertExactJson(['connected' => true]);
});

it('does not count another user\'s device as connected', function () {
    $user = member();
    $this->actingAs($user)->postJson('/connect/code')->assertOk();
    [$other] = pairedDevice();
    $other->forceFill(['last_seen_at' => now()->addMinute()])->save();
    $this->getJson('/connect/status')->assertExactJson(['connected' => false]);
});

it('notes on the connect page that reinstalling brings in the last month of token history', function () {
    $this->actingAs(member())->get('/connect')->assertOk()
        ->assertSee('Installing or reinstalling the helper also brings in about the last month of your token history.');
});

it('marks this browser as paired once its Mac connects, so the office may look for the helper', function () {
    $this->actingAs(member())->get('/connect')->assertOk()
        ->assertSee("localStorage.setItem('vo.helperPaired', '1')", false);
});

it('sizes the pairing code to fit a phone screen', function () {
    $this->actingAs(member())->get('/connect')->assertOk()->assertSee('font-size:clamp(1.1rem,6vw,1.8rem)', false);
});
