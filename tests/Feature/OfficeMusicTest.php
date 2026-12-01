<?php

use App\Models\OfficeSetting;
use App\Models\User;
use App\Support\JamLink;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function musicAdmin(): User
{
    $u = User::factory()->withTwoFactor()->create(['name' => 'Matt Boss']);
    $u->is_admin = true;
    $u->save();

    return $u;
}

dataset('good links', [
    'jam' => 'https://open.spotify.com/socialsession/abc123?si=x',
    'playlist' => 'https://open.spotify.com/playlist/37i9dQZF1DX',
    'album' => 'https://open.spotify.com/album/1',
    'track' => 'https://open.spotify.com/track/1',
    'short' => 'https://spotify.link/AbCd',
    'applink' => 'https://spotify.app.link/xyz?a=b',
    'padded + upper host' => ['  https://OPEN.spotify.com/socialsession/abc  ', 'https://open.spotify.com/socialsession/abc'],
]);

dataset('bad links', [
    'javascript' => 'javascript:alert(1)',
    'http' => 'http://open.spotify.com/socialsession/abc',
    'lookalike suffix' => 'https://open.spotify.com.evil.test/socialsession/abc',
    'lookalike prefix' => 'https://evilopen.spotify.com/socialsession/abc',
    'other host' => 'https://example.test/socialsession/abc',
    'userinfo' => 'https://user:pw@open.spotify.com/socialsession/abc',
    'userinfo trick' => 'https://open.spotify.com@evil.test/socialsession/abc',
    'userinfo trick 2' => 'https://evil.test@open.spotify.com/socialsession/abc',
    'backslash' => 'https://evil.test\@open.spotify.com/socialsession/abc',
    'port' => 'https://open.spotify.com:8443/socialsession/abc',
    'wrong path' => 'https://open.spotify.com/user/someone',
    'empty path' => 'https://open.spotify.com/socialsession/',
    'no path' => 'https://open.spotify.com',
    'inner space' => 'https://open.spotify.com/socialsession/a b',
    'too long' => 'https://open.spotify.com/socialsession/'.str_repeat('a', 300),
    'scheme-less' => 'open.spotify.com/socialsession/abc',
    'empty' => '',
]);

it('accepts Spotify links and normalises them', function (string $raw, ?string $want = null) {
    expect(JamLink::normalise($raw))->toBe($want ?? $raw);
})->with('good links');

it('rejects everything else', function (string $raw) {
    expect(JamLink::normalise($raw))->toBeNull();
})->with('bad links');

it('lets an admin save, then clear, the Jam link', function () {
    $admin = musicAdmin();
    $this->actingAs($admin)->get('/admin/music')->assertOk()->assertSee('Office Jam');

    $this->actingAs($admin)->put('/admin/music', ['url' => ' https://open.spotify.com/socialsession/demo ', 'label' => '  Friday focus '])
        ->assertRedirect('/admin/music');
    $row = OfficeSetting::row('music');
    expect($row->value)->toBe(['url' => 'https://open.spotify.com/socialsession/demo', 'label' => 'Friday focus'])
        ->and($row->updated_by)->toBe($admin->id);
    $this->actingAs($admin)->get('/admin/music')->assertSee('Matt Boss');

    $this->actingAs($admin)->delete('/admin/music')->assertRedirect('/admin/music');
    expect(OfficeSetting::get('music'))->toBeNull();
});

it('refuses a bad link or a long label with a clear message and saves nothing', function () {
    $admin = musicAdmin();
    $this->actingAs($admin)->put('/admin/music', ['url' => 'https://evil.test/x'])
        ->assertSessionHasErrors(['url' => JamLink::MESSAGE]);
    $this->actingAs($admin)->put('/admin/music', ['url' => 'javascript:alert(1)'])->assertSessionHasErrors('url');
    $this->actingAs($admin)->put('/admin/music', ['url' => 'https://open.spotify.com/socialsession/a', 'label' => str_repeat('x', 41)])
        ->assertSessionHasErrors('label');
    expect(OfficeSetting::get('music'))->toBeNull();
});

it('keeps the admin music routes admin-only', function () {
    $member = User::factory()->withTwoFactor()->create();
    $this->actingAs($member);
    $this->get('/admin/music')->assertForbidden();
    $this->put('/admin/music', ['url' => 'https://open.spotify.com/socialsession/a'])->assertForbidden();
    $this->delete('/admin/music')->assertForbidden();
    expect(OfficeSetting::get('music'))->toBeNull();
});

it('puts the Jam in the feed as music, or null', function () {
    $admin = musicAdmin();
    app('auth')->forgetGuards();
    expect($this->actingAs($admin)->getJson('/api/v1/office')->json('music'))->toBeNull();

    OfficeSetting::put('music', ['url' => 'https://open.spotify.com/socialsession/demo', 'label' => 'Focus'], $admin);
    app('auth')->forgetGuards();
    $music = $this->actingAs(User::factory()->withTwoFactor()->create())->getJson('/api/v1/office')->json('music');
    expect($music)->toMatchArray(['url' => 'https://open.spotify.com/socialsession/demo', 'label' => 'Focus', 'setBy' => 'Matt'])
        ->and($music['setAt'])->toBeInt();
});

it('serves the QR as an uncached SVG, 404 when there is no Jam', function () {
    $member = User::factory()->withTwoFactor()->create();
    $this->actingAs($member)->get('/music/qr.svg')->assertNotFound();

    OfficeSetting::put('music', ['url' => 'https://open.spotify.com/socialsession/demo', 'label' => '']);
    $r = $this->actingAs($member)->get('/music/qr.svg')->assertOk();
    expect($r->headers->get('Content-Type'))->toStartWith('image/svg+xml')
        ->and($r->headers->get('Cache-Control'))->toContain('no-store')
        ->and($r->getContent())->toContain('<svg');
});

it('needs sign-in and two-factor for the QR', function () {
    $this->get('/music/qr.svg')->assertRedirect();
    $this->actingAs(User::factory()->create())->get('/music/qr.svg')->assertRedirect();
});
