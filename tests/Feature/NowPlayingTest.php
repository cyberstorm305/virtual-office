<?php

use App\Models\OfficeSetting;
use App\Models\User;
use App\Support\NowPlaying;
use App\Support\Spotify;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

const NP_URL = 'https://api.spotify.com/v1/me/player/currently-playing';
const NP_TOKEN_URL = 'https://accounts.spotify.com/api/token';
const NP_ART = 'https://i.scdn.co/image/ab67616d00001e02ff9ca10b55ce82ae553c8228';

beforeEach(function () {
    Http::preventStrayRequests();
    config(['services.spotify.client_id' => 'test-client', 'services.spotify.client_secret' => 'test-secret']);
});

function npAdmin(): User
{
    $u = User::factory()->withTwoFactor()->create(['name' => 'Matt Boss']);
    $u->is_admin = true;
    $u->save();

    return $u;
}

/** Store a connected Spotify account directly (tokens encrypted, as connect() does). */
function npConnect(array $over = []): void
{
    OfficeSetting::put(Spotify::KEY, [
        'access_token' => Crypt::encryptString('ACCESS-OLD'),
        'refresh_token' => Crypt::encryptString('REFRESH-1'),
        'expires_at' => now()->addHour()->timestamp,
        'display_name' => 'Office DJ', 'connected_by' => null, 'connected_at' => now()->timestamp, 'needs_reconnect' => false,
        ...$over,
    ]);
}

function npTrack(array $over = []): array
{
    return array_replace_recursive([
        'is_playing' => true, 'progress_ms' => 83_000, 'currently_playing_type' => 'track',
        'item' => [
            'type' => 'track', 'name' => 'Midnight City', 'duration_ms' => 243_000,
            'artists' => [['name' => 'M83'], ['name' => 'Someone Else']],
            'album' => ['name' => 'Hurry Up, We\'re Dreaming', 'images' => [
                ['url' => 'https://i.scdn.co/image/ab67616d0000b273ff9ca10b55ce82ae553c8228', 'width' => 640],
                ['url' => NP_ART, 'width' => 300],
                ['url' => 'https://i.scdn.co/image/ab67616d00004851ff9ca10b55ce82ae553c8228', 'width' => 64],
            ]],
            'external_urls' => ['spotify' => 'https://open.spotify.com/track/6GyFP1nfCDB8lbD2bG0Hq9'],
        ],
    ], $over);
}

function npFeed(User $u): array
{
    app('auth')->forgetGuards();

    return test()->actingAs($u)->getJson('/api/v1/office')->assertOk()->json();
}

// --- OAuth -------------------------------------------------------------------------------------

it('sends the admin to Spotify with a session state, the scopes and the callback URI', function () {
    $r = $this->actingAs(npAdmin())->get('/admin/music/spotify/connect')->assertRedirect();
    $url = $r->headers->get('Location');
    expect($url)->toStartWith('https://accounts.spotify.com/authorize?');
    parse_str(parse_url($url, PHP_URL_QUERY), $q);
    expect($q)->toMatchArray([
        'client_id' => 'test-client', 'response_type' => 'code', 'show_dialog' => 'true',
        'scope' => 'user-read-currently-playing user-read-playback-state',
        'redirect_uri' => Spotify::redirectUri(),
    ])->and($q['state'])->toHaveLength(40)->toBe(session('spotify_oauth_state'));
});

it('shows setup instructions instead of Connect when the client id/secret are missing', function () {
    config(['services.spotify.client_id' => null]);
    $admin = npAdmin();
    $this->actingAs($admin)->get('/admin/music')->assertOk()
        ->assertSee('SPOTIFY_CLIENT_ID')->assertSee(Spotify::redirectUri())->assertDontSee('Connect Spotify');
    $this->actingAs($admin)->get('/admin/music/spotify/connect')->assertRedirect('/admin/music')->assertSessionHas('spotify_error');
});

it('rejects a callback with a missing, wrong or reused state and never calls Spotify', function () {
    Http::fake();
    $admin = npAdmin();
    $this->actingAs($admin)->get('/admin/music/spotify/callback?code=abc')->assertRedirect('/admin/music')->assertSessionHas('spotify_error');

    $this->withSession(['spotify_oauth_state' => 'good-state'])->get('/admin/music/spotify/callback?code=abc&state=bad-state')
        ->assertRedirect('/admin/music')->assertSessionHas('spotify_error');
    expect(session()->has('spotify_oauth_state'))->toBeFalse();   // a wrong guess burns the state too
    // reused: the state was consumed above, so the right value no longer works
    $this->get('/admin/music/spotify/callback?code=abc&state=good-state')->assertSessionHas('spotify_error');

    Http::assertNothingSent();
    expect(OfficeSetting::get(Spotify::KEY))->toBeNull();
});

it('exchanges the code, stores the tokens encrypted and shows who is connected', function () {
    Http::fake([
        NP_TOKEN_URL => Http::response(['access_token' => 'PLAIN-ACCESS-TOKEN', 'refresh_token' => 'PLAIN-REFRESH-TOKEN', 'expires_in' => 3600, 'token_type' => 'Bearer']),
        'https://api.spotify.com/v1/me' => Http::response(['id' => 'dj', 'display_name' => 'Office DJ']),
    ]);
    Log::spy();
    $admin = npAdmin();
    $this->actingAs($admin)->withSession(['spotify_oauth_state' => 'st8'])
        ->get('/admin/music/spotify/callback?code=the-code&state=st8')
        ->assertRedirect('/admin/music')->assertSessionHas('status', 'Spotify connected as Office DJ.');

    Http::assertSent(fn (HttpRequest $r) => $r->url() === NP_TOKEN_URL
        && $r['grant_type'] === 'authorization_code' && $r['code'] === 'the-code' && $r['redirect_uri'] === Spotify::redirectUri()
        && $r->hasHeader('Authorization', 'Basic '.base64_encode('test-client:test-secret')));
    Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api.spotify.com/v1/me' && $r->hasHeader('Authorization', 'Bearer PLAIN-ACCESS-TOKEN'));

    $raw = DB::table('office_settings')->where('key', 'spotify')->value('value');
    expect($raw)->not->toContain('PLAIN-ACCESS-TOKEN')->not->toContain('PLAIN-REFRESH-TOKEN');
    $v = OfficeSetting::get(Spotify::KEY);
    expect(Crypt::decryptString($v['access_token']))->toBe('PLAIN-ACCESS-TOKEN')
        ->and(Crypt::decryptString($v['refresh_token']))->toBe('PLAIN-REFRESH-TOKEN')
        ->and($v)->toMatchArray(['display_name' => 'Office DJ', 'connected_by' => $admin->id, 'needs_reconnect' => false]);
    Log::shouldNotHaveReceived('warning');

    $this->actingAs($admin)->get('/admin/music')->assertSee('Connected as')->assertSee('Office DJ')->assertSee('Matt Boss')
        ->assertSee('Disconnect')->assertDontSee('PLAIN-');
});

it('reports a refused token exchange with a clear message and stores nothing', function () {
    Http::fake([NP_TOKEN_URL => Http::response(['error' => 'invalid_grant'], 400)]);
    $this->actingAs(npAdmin())->withSession(['spotify_oauth_state' => 's'])->get('/admin/music/spotify/callback?code=x&state=s')
        ->assertRedirect('/admin/music')->assertSessionHas('spotify_error', fn ($m) => str_contains($m, 'HTTP 400'));
    expect(OfficeSetting::get(Spotify::KEY))->toBeNull();
});

it('treats a denied consent as cancelled', function () {
    Http::fake();
    $this->actingAs(npAdmin())->withSession(['spotify_oauth_state' => 's'])->get('/admin/music/spotify/callback?error=access_denied&state=s')
        ->assertSessionHas('spotify_error', 'Spotify connection cancelled.');
    Http::assertNothingSent();
});

it('disconnects', function () {
    npConnect();
    Cache::put(NowPlaying::key(NowPlaying::CACHE_KEY), ['nowPlaying' => ['title' => 'x'], 'spotify' => true], 60);
    $this->actingAs(npAdmin())->delete('/admin/music/spotify')->assertRedirect('/admin/music');
    expect(OfficeSetting::get(Spotify::KEY))->toBeNull()->and(Cache::has(NowPlaying::key(NowPlaying::CACHE_KEY)))->toBeFalse();
});

it('keeps every Spotify admin route admin-only', function () {
    Http::fake();
    npConnect();
    $this->actingAs(User::factory()->withTwoFactor()->create());
    $this->get('/admin/music/spotify/connect')->assertForbidden();
    $this->withSession(['spotify_oauth_state' => 's'])->get('/admin/music/spotify/callback?code=x&state=s')->assertForbidden();
    $this->delete('/admin/music/spotify')->assertForbidden();
    expect(OfficeSetting::get(Spotify::KEY))->not->toBeNull();
    Http::assertNothingSent();
});

// --- Tokens ------------------------------------------------------------------------------------

it('refreshes an expired access token and keeps a rotated refresh token', function () {
    npConnect(['expires_at' => now()->subMinute()->timestamp]);
    Http::fake([
        NP_TOKEN_URL => Http::response(['access_token' => 'ACCESS-NEW', 'refresh_token' => 'REFRESH-2', 'expires_in' => 3600]),
        NP_URL => Http::response(npTrack()),
    ]);
    expect(NowPlaying::current()['title'])->toBe('Midnight City');

    Http::assertSent(fn (HttpRequest $r) => $r->url() === NP_TOKEN_URL && $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'REFRESH-1');
    Http::assertSent(fn (HttpRequest $r) => $r->url() === NP_URL && $r->hasHeader('Authorization', 'Bearer ACCESS-NEW'));
    $v = OfficeSetting::get(Spotify::KEY);
    expect(Crypt::decryptString($v['access_token']))->toBe('ACCESS-NEW')
        ->and(Crypt::decryptString($v['refresh_token']))->toBe('REFRESH-2')
        ->and($v['expires_at'])->toBeGreaterThan(now()->addMinutes(50)->timestamp);
});

it('refreshes once after a 401 and retries', function () {
    npConnect();
    Http::fake([
        NP_TOKEN_URL => Http::response(['access_token' => 'ACCESS-NEW', 'expires_in' => 3600]),
        NP_URL => Http::sequence()->push(['error' => ['status' => 401]], 401)->push(npTrack()),
    ]);
    expect(NowPlaying::current()['title'])->toBe('Midnight City');
    Http::assertSentCount(3);
    expect(Crypt::decryptString(OfficeSetting::get(Spotify::KEY)['refresh_token']))->toBe('REFRESH-1');   // not rotated: kept
});

it('flags needsReconnect when the refresh token is revoked (invalid_grant)', function () {
    npConnect(['expires_at' => now()->subMinute()->timestamp]);
    Http::fake([NP_TOKEN_URL => Http::response(['error' => 'invalid_grant', 'error_description' => 'Refresh token revoked'], 400)]);
    expect(NowPlaying::current())->toBeNull();
    $v = OfficeSetting::get(Spotify::KEY);
    expect($v['needs_reconnect'])->toBeTrue()->and($v['display_name'])->toBe('Office DJ')
        ->and($v)->not->toHaveKey('refresh_token')->not->toHaveKey('access_token');

    $this->actingAs(npAdmin())->get('/admin/music')->assertSee('Reconnect Spotify');
    NowPlaying::forget();
    expect(NowPlaying::current())->toBeNull();
    Http::assertSentCount(1);   // flagged: no more calls until reconnected
});

// --- Now playing -------------------------------------------------------------------------------

it('maps the currently playing track to the safe feed shape', function () {
    npConnect();
    Http::fake([NP_URL => Http::response(npTrack())]);
    $this->travelTo(now()->startOfSecond());
    expect(NowPlaying::current())->toBe([
        'title' => 'Midnight City', 'artists' => 'M83, Someone Else', 'album' => 'Hurry Up, We\'re Dreaming', 'art' => NP_ART,
        'isPlaying' => true, 'progressMs' => 83_000, 'durationMs' => 243_000,
        'trackUrl' => 'https://open.spotify.com/track/6GyFP1nfCDB8lbD2bG0Hq9', 'observedAt' => now()->getTimestampMs(),
    ]);
    Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Bearer ACCESS-OLD'));
});

it('returns null for 204 (nothing playing) and for an ad with no item', function () {
    npConnect();
    Http::fake([NP_URL => Http::sequence()->push('', 204)->push(['is_playing' => true, 'currently_playing_type' => 'ad', 'item' => null])]);
    expect(NowPlaying::current())->toBeNull();
    NowPlaying::forget();
    expect(NowPlaying::current())->toBeNull();
});

it('keeps a podcast episode with no album art', function () {
    $np = NowPlaying::map(['is_playing' => false, 'progress_ms' => 5, 'item' => [
        'type' => 'episode', 'name' => 'Episode 12', 'duration_ms' => 3_600_000, 'show' => ['name' => 'Dev Talk'], 'images' => [],
        'external_urls' => ['spotify' => 'https://open.spotify.com/episode/abc'],
    ]], 1);
    expect($np)->toMatchArray(['title' => 'Episode 12', 'artists' => 'Dev Talk', 'album' => 'Dev Talk', 'art' => null, 'isPlaying' => false, 'trackUrl' => null]);
});

it('drops art and links that are not on the exact Spotify hosts, and caps long text', function (string $art, string $url) {
    $np = NowPlaying::map(npTrack(['item' => ['name' => str_repeat('T', 300), 'album' => ['images' => [['url' => $art, 'width' => 300]]], 'external_urls' => ['spotify' => $url]]]), 1);
    expect($np['art'])->toBeNull()->and($np['trackUrl'])->toBeNull()->and(mb_strlen($np['title']))->toBe(120);
})->with([
    'other host' => ['https://evil.test/image/ab67616d00001e02ff9ca10b55ce82ae', 'https://evil.test/track/abc'],
    'lookalike' => ['https://i.scdn.co.evil.test/image/ab67616d00001e02ff9ca10b', 'https://open.spotify.com.evil.test/track/abc'],
    'http' => ['http://i.scdn.co/image/ab67616d00001e02ff9ca10b55ce82ae', 'http://open.spotify.com/track/abc'],
    'userinfo' => ['https://i.scdn.co@evil.test/image/ab67616d00001e02ff9ca10b', 'https://open.spotify.com@evil.test/track/abc'],
    'not hex / extra' => ["https://i.scdn.co/image/ab67616d00001e02ff9ca10b55ce82ae\n", 'https://open.spotify.com/track/abc?x=<b>'],
    'javascript' => ['javascript:alert(1)', 'javascript:alert(1)'],
]);

it('calls Spotify once for many feed polls within 10 s, then again after', function () {
    npConnect();
    Http::fake([NP_URL => Http::response(npTrack())]);
    $u = User::factory()->withTwoFactor()->create();
    foreach (range(1, 5) as $_) {
        expect(npFeed($u)['music']['nowPlaying']['title'])->toBe('Midnight City');
    }
    Http::assertSentCount(1);
    $this->travel(11)->seconds();
    npFeed($u);
    Http::assertSentCount(2);
});

it('backs off for 30 s after an error and logs it once, without tokens', function () {
    npConnect();
    Http::fake([NP_URL => Http::response(['error' => 'boom'], 502)]);
    Log::spy();
    expect(NowPlaying::current())->toBeNull();
    $this->travel(15)->seconds();
    expect(NowPlaying::current())->toBeNull();
    Http::assertSentCount(1);
    $this->travel(16)->seconds();
    NowPlaying::current();
    Http::assertSentCount(2);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn ($m) => ! str_contains($m, 'ACCESS') && str_contains($m, '502'));
});

it('backs off on a network error too', function () {
    npConnect();
    $calls = 0;
    Http::fake([NP_URL => function () use (&$calls) {
        $calls++;
        throw new ConnectionException('cURL error 28');
    }]);
    expect(NowPlaying::current())->toBeNull();
    $this->travel(20)->seconds();
    expect(NowPlaying::current())->toBeNull()->and($calls)->toBe(1);
});

it('honours Retry-After on a 429', function () {
    npConnect();
    Http::fake([NP_URL => Http::sequence()->push('', 429, ['Retry-After' => '120'])->push(npTrack())]);
    expect(NowPlaying::current())->toBeNull();
    $this->travel(100)->seconds();
    expect(NowPlaying::current())->toBeNull();
    Http::assertSentCount(1);
    $this->travel(21)->seconds();
    expect(NowPlaying::current()['title'])->toBe('Midnight City');
});

it('makes no Spotify call when it is not configured or not connected', function () {
    Http::fake();
    expect(NowPlaying::current())->toBeNull();
    config(['services.spotify.client_id' => null]);
    NowPlaying::forget();
    npConnect();
    expect(NowPlaying::current())->toBeNull();
    Http::assertNothingSent();
});

// --- Feed --------------------------------------------------------------------------------------

it('puts nowPlaying inside music, with or without a Jam, and never a token', function () {
    npConnect();
    Http::fake([NP_URL => Http::response(npTrack())]);
    $u = User::factory()->withTwoFactor()->create();

    $music = npFeed($u)['music'];
    expect($music)->toMatchArray(['url' => null, 'label' => '', 'setBy' => null, 'setAt' => null, 'spotify' => true])
        ->and($music['nowPlaying'])->toMatchArray(['title' => 'Midnight City', 'art' => NP_ART]);

    OfficeSetting::put('music', ['url' => 'https://open.spotify.com/socialsession/demo', 'label' => 'Focus'], npAdmin());
    $music = npFeed($u)['music'];
    expect($music['url'])->toBe('https://open.spotify.com/socialsession/demo')->and($music['nowPlaying']['artists'])->toBe('M83, Someone Else');

    app('auth')->forgetGuards();
    $json = $this->actingAs($u)->getJson('/api/v1/office')->getContent();
    $v = OfficeSetting::get(Spotify::KEY);
    expect($json)->not->toContain('ACCESS-OLD')->not->toContain('REFRESH-1')
        ->not->toContain($v['access_token'])->not->toContain($v['refresh_token'])->not->toContain('Office DJ');
});

it('keeps nowPlaying null next to a Jam when nothing plays, and music null with neither', function () {
    npConnect();
    Http::fake([NP_URL => Http::response('', 204)]);
    $u = User::factory()->withTwoFactor()->create();
    expect(npFeed($u)['music'])->toBeNull();
    OfficeSetting::put('music', ['url' => 'https://open.spotify.com/socialsession/demo', 'label' => '']);
    expect(npFeed($u)['music'])->toHaveKey('nowPlaying')->and(npFeed($u)['music']['nowPlaying'])->toBeNull();
});

it('adds no query to a feed poll while the now-playing cache is warm', function () {
    npConnect();
    Http::fake([NP_URL => Http::response(npTrack())]);
    $u = User::factory()->withTwoFactor()->create();
    npFeed($u);   // warms the cache (the miss reads the spotify setting once)
    $count = function () use ($u) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        npFeed($u);

        return count(DB::getQueryLog());
    };
    $warm = $count();
    Cache::forget(NowPlaying::key(NowPlaying::CACHE_KEY));
    config(['services.spotify.client_id' => null]);   // switched off: same count as a warm cache
    expect($count())->toBe($warm);
});

// --- Review fixes ------------------------------------------------------------------------------

it('builds the redirect URI from APP_URL, never the request host', function () {
    config(['app.url' => 'https://office.example.test']);
    $r = $this->actingAs(npAdmin())->get('http://evil.test/admin/music/spotify/connect')->assertRedirect();
    parse_str(parse_url($r->headers->get('Location'), PHP_URL_QUERY), $q);
    expect($q['redirect_uri'])->toBe('https://office.example.test/admin/music/spotify/callback');
});

it('refuses a replayed callback after a successful exchange, without a second token POST', function () {
    Http::fake([
        NP_TOKEN_URL => Http::response(['access_token' => 'A', 'refresh_token' => 'R', 'expires_in' => 3600]),
        'https://api.spotify.com/v1/me' => Http::response(['id' => 'dj', 'display_name' => 'Office DJ']),
    ]);
    $admin = npAdmin();
    $this->actingAs($admin)->withSession(['spotify_oauth_state' => 'st8'])
        ->get('/admin/music/spotify/callback?code=the-code&state=st8')->assertSessionHas('status');
    $this->actingAs($admin)->get('/admin/music/spotify/callback?code=the-code&state=st8')
        ->assertRedirect('/admin/music')->assertSessionHas('spotify_error');
    Http::assertSentCount(2);   // one token POST + one /me, from the first callback only
});

it('names a Spotify user with no usable display name or id "Spotify user"', function () {
    Http::fake([
        NP_TOKEN_URL => Http::response(['access_token' => 'A', 'refresh_token' => 'R', 'expires_in' => 3600]),
        'https://api.spotify.com/v1/me' => Http::response(['id' => ['x'], 'display_name' => 42]),
    ]);
    $this->actingAs(npAdmin())->withSession(['spotify_oauth_state' => 's'])->get('/admin/music/spotify/callback?code=c&state=s')
        ->assertSessionHas('status', 'Spotify connected as Spotify user.');
    expect(OfficeSetting::get(Spotify::KEY)['display_name'])->toBe('Spotify user');
});

it('lets a non-Spotify failure in the callback be a normal 500, not a flash', function () {
    Http::fake([
        NP_TOKEN_URL => Http::response(['access_token' => 'A', 'refresh_token' => 'R', 'expires_in' => 3600]),
        'https://api.spotify.com/v1/me' => Http::response(['id' => 'dj']),
    ]);
    OfficeSetting::saving(fn () => throw new RuntimeException('SQLSTATE[HY000] something'));
    $this->withoutExceptionHandling();
    expect(fn () => $this->actingAs(npAdmin())->withSession(['spotify_oauth_state' => 's'])->get('/admin/music/spotify/callback?code=c&state=s'))
        ->toThrow(RuntimeException::class, 'SQLSTATE');
});

it('does not flag needs_reconnect when another request rotated the refresh token meanwhile', function () {
    npConnect(['expires_at' => now()->subMinute()->timestamp]);
    Log::spy();
    Http::fake([NP_TOKEN_URL => function () {
        // a concurrent refresher stored a new refresh token before our (old-token) refresh was refused
        $row = OfficeSetting::row(Spotify::KEY);
        $row->value = [...$row->value, 'refresh_token' => Crypt::encryptString('REFRESH-2')];
        $row->save();

        return Http::response(['error' => 'invalid_grant'], 400);
    }]);
    expect(Spotify::accessToken())->toBeNull();
    $v = OfficeSetting::get(Spotify::KEY);
    expect($v['needs_reconnect'])->toBeFalse()->and(Crypt::decryptString($v['refresh_token']))->toBe('REFRESH-2');
    Log::shouldNotHaveReceived('warning');
});

it('does not write stale tokens over a newer refresh', function () {
    npConnect(['expires_at' => now()->subMinute()->timestamp]);
    Http::fake([NP_TOKEN_URL => function () {
        $row = OfficeSetting::row(Spotify::KEY);
        $row->value = [...$row->value, 'refresh_token' => Crypt::encryptString('REFRESH-2'), 'access_token' => Crypt::encryptString('ACCESS-2')];
        $row->save();

        return Http::response(['access_token' => 'ACCESS-STALE', 'refresh_token' => 'REFRESH-STALE', 'expires_in' => 3600]);
    }]);
    expect(Spotify::accessToken())->toBe('ACCESS-STALE');   // usable for this one call
    $v = OfficeSetting::get(Spotify::KEY);
    expect(Crypt::decryptString($v['access_token']))->toBe('ACCESS-2')->and(Crypt::decryptString($v['refresh_token']))->toBe('REFRESH-2');
});

it('logs one warning when the connection needs reconnecting', function () {
    npConnect(['expires_at' => now()->subMinute()->timestamp]);
    Log::spy();
    Http::fake([NP_TOKEN_URL => Http::response(['error' => 'invalid_grant'], 400)]);
    Spotify::accessToken();
    Spotify::accessToken();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn ($m) => str_contains($m, 'needs reconnecting'));
});

it('lets only one request fetch at a time; the others get the last known value', function () {
    npConnect();
    Http::fake([NP_URL => Http::response(npTrack())]);
    $last = ['nowPlaying' => ['title' => 'Earlier Song'], 'spotify' => true];
    Cache::put(NowPlaying::key(NowPlaying::LAST_KEY), $last, 300);
    $held = Cache::lock(NowPlaying::key(NowPlaying::LOCK_KEY), 10);
    expect($held->get())->toBeTrue();   // another request is fetching

    $u = User::factory()->withTwoFactor()->create();
    foreach (range(1, 3) as $_) {
        expect(npFeed($u)['music']['nowPlaying']['title'])->toBe('Earlier Song');
    }
    Http::assertNothingSent();

    $held->release();
    expect(npFeed($u)['music']['nowPlaying']['title'])->toBe('Midnight City');
    Http::assertSentCount(1);
});

it('returns nothing when the lock is busy and nothing is known yet', function () {
    npConnect();
    Http::fake();
    Cache::lock(NowPlaying::key(NowPlaying::LOCK_KEY), 10)->get();
    expect(NowPlaying::state())->toBe(['nowPlaying' => null, 'spotify' => false]);
    Http::assertNothingSent();
});

it('treats stored tokens that no longer decrypt as needing a reconnect', function () {
    npConnect(['refresh_token' => 'not-a-ciphertext', 'access_token' => 'also-not']);
    Http::fake();
    expect(NowPlaying::current())->toBeNull();
    expect(OfficeSetting::get(Spotify::KEY)['needs_reconnect'])->toBeTrue();
    Http::assertNothingSent();
    $this->actingAs(npAdmin())->get('/admin/music')->assertSee('Reconnect Spotify');
});

it('shows a connection with undecryptable tokens as Reconnect on the admin page before any poll', function () {
    npConnect(['refresh_token' => 'garbage']);
    $this->actingAs(npAdmin())->get('/admin/music')->assertSee('Reconnect Spotify')->assertDontSee('Connected as');
});

it('tells the feed whether a Spotify account is linked', function () {
    OfficeSetting::put('music', ['url' => 'https://open.spotify.com/socialsession/demo', 'label' => '']);
    $u = User::factory()->withTwoFactor()->create();
    Http::fake([NP_URL => Http::response('', 204)]);
    expect(npFeed($u)['music']['spotify'])->toBeFalse();   // not connected

    npConnect();
    NowPlaying::forget();
    expect(npFeed($u)['music']['spotify'])->toBeTrue();   // connected, nothing playing

    npConnect(['needs_reconnect' => true]);
    NowPlaying::forget();
    expect(npFeed($u)['music']['spotify'])->toBeFalse();
});

it('gives Docker-first Spotify setup steps, with the non-Docker route as a footnote', function () {
    config(['services.spotify.client_id' => null]);
    $html = $this->actingAs(npAdmin())->get('/admin/music')->assertOk()
        ->assertSee('office.env')
        ->assertSee('docker compose up -d')
        ->assertSee('Not using Docker?')
        ->getContent();
    // The Docker step comes first; config:cache only appears in the footnote after it.
    expect(strpos($html, 'docker compose up -d'))->toBeLessThan(strpos($html, 'Not using Docker?'))
        ->and(strpos($html, 'Not using Docker?'))->toBeLessThan(strpos($html, 'config:cache'));
});

it('lets long code wrap so the music page does not scroll sideways on phones', function () {
    $this->actingAs(npAdmin())->get('/admin/music')->assertOk()->assertSee('code { overflow-wrap: anywhere; }', false);
});
