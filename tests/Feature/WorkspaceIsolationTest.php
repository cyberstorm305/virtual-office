<?php

use App\Models\Agent;
use App\Models\Company;
use App\Models\Device;
use App\Models\Invitation;
use App\Models\OfficeSetting;
use App\Models\PairingCode;
use App\Models\User;
use App\Models\Workspace;
use App\Support\NowPlaying;
use App\Support\PairingCodes;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\MissingWorkspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

/** A second customer, "Acme", with its own team, admin, Mac and a live agent. */
function acme(): array
{
    $ws = Workspace::forceCreate(['name' => 'Acme', 'slug' => 'acme']);
    $team = Company::forceCreate(['workspace_id' => $ws->id, 'name' => 'Acme', 'slug' => 'acme', 'accent' => '#ff8800']);
    $admin = User::factory()->withTwoFactor()->create(['workspace_id' => $ws->id, 'company_id' => $team->id, 'name' => 'Ada Acme']);
    $admin->forceFill(['is_admin' => true])->save();
    $ws->forceFill(['owner_id' => $admin->id])->save();
    [$device, $token] = pairedDevice($admin);
    sendReport($token, [s('acme-session', ['name' => 'Acme agent', 'state' => 'waiting'])]);
    app('auth')->forgetGuards();
    app('auth')->shouldUse('web'); // the helper report switched the default guard to sanctum

    return ['workspace' => $ws, 'team' => $team, 'admin' => $admin, 'device' => $device, 'token' => $token,
        'agent' => app(CurrentWorkspace::class)->acrossAll(fn () => Agent::where('workspace_id', $ws->id)->firstOrFail())];
}

/** An admin of the install's own office (Initech, from OFFICE_NAME in phpunit.xml). */
function homeAdmin(): User
{
    $u = User::factory()->withTwoFactor()->create(['name' => 'Rita Initech']);
    $u->forceFill(['is_admin' => true])->save();

    return $u;
}

function feedAs(User $user): array
{
    app('auth')->forgetGuards();

    return test()->actingAs($user)->getJson('/api/v1/office')->assertOk()->json();
}

it('gives devices and agents the workspace of the person who paired', function () {
    $a = acme();

    expect($a['device']->fresh()->workspace_id)->toBe($a['workspace']->id)
        ->and($a['agent']->workspace_id)->toBe($a['workspace']->id);
});

it('shows each office only its own people, agents and done-today', function () {
    $a = acme();
    $rita = homeAdmin();
    [, $t] = pairedDevice($rita);
    sendReport($t, [s('initech-session', ['name' => 'Initech agent'])]);

    $home = feedAs($rita);
    $acme = feedAs($a['admin']);

    expect(collect($home['people'])->pluck('name')->all())->toBe(['Rita Initech'])
        ->and(collect($home['agents'])->pluck('name')->all())->toBe(['Initech agent'])
        ->and(collect($acme['people'])->pluck('name')->all())->toBe(['Ada Acme'])
        ->and(collect($acme['agents'])->pluck('name')->all())->toBe(['Acme agent'])
        ->and($acme['people'][0]['company']['slug'])->toBe('acme');
});

it('keeps the people admin page to the admin\'s own office', function () {
    $a = acme();

    $this->actingAs(homeAdmin())->get('/admin/people')->assertOk()->assertDontSee('Ada Acme');
});

it('404s every admin action aimed at another office\'s person or Mac', function () {
    $a = acme();
    $rita = homeAdmin();
    $id = $a['admin']->id;

    $this->actingAs($rita)->patch("/admin/people/$id/name", ['name' => 'Hacked'])->assertNotFound();
    $this->actingAs($rita)->post("/admin/people/$id/reset-link")->assertNotFound();
    $this->actingAs($rita)->post("/admin/people/$id/reset-2fa")->assertNotFound();
    $this->actingAs($rita)->delete("/admin/people/$id")->assertNotFound();
    $this->actingAs($rita)->delete("/admin/devices/{$a['device']->id}")->assertNotFound();
    $this->actingAs($rita)->delete("/settings/macs/{$a['device']->id}")->assertNotFound();

    expect($a['admin']->fresh()->name)->toBe('Ada Acme')
        ->and(Device::withoutGlobalScopes()->whereKey($a['device']->id)->exists())->toBeTrue();
});

it('404s parking another office\'s agent', function () {
    $a = acme();

    $this->actingAs(homeAdmin())->postJson("/api/v1/agents/{$a['agent']->id}/park")->assertNotFound();
    $this->actingAs(homeAdmin())->postJson("/api/v1/agents/{$a['agent']->id}/unpark")->assertNotFound();
});

it('refuses an invite into another office\'s team', function () {
    $a = acme();

    $this->actingAs(homeAdmin())->post('/admin/invites', ['email' => 'x@example.test', 'company_id' => $a['team']->id])
        ->assertSessionHasErrors('company_id');
    expect(Invitation::withoutGlobalScopes()->count())->toBe(0);
});

it('404s cancelling another office\'s invite and never lists it', function () {
    $a = acme();
    app(CurrentWorkspace::class)->set($a['workspace']);
    ['invitation' => $invitation] = Invitation::issue('acme-new@example.test', $a['admin'], $a['team']);
    app(CurrentWorkspace::class)->set(null);
    $rita = homeAdmin();

    $this->actingAs($rita)->get('/admin/people')->assertOk()->assertDontSee('acme-new@example.test');
    $this->actingAs($rita)->delete("/admin/invites/{$invitation->id}")->assertNotFound();

    expect(Invitation::withoutGlobalScopes()->whereKey($invitation->id)->exists())->toBeTrue();
});

it('puts an invited person in the inviting office', function () {
    $a = acme();
    ['url' => $url] = (function () use ($a) {
        app(CurrentWorkspace::class)->set($a['workspace']);

        return Invitation::issue('new@example.test', $a['admin'], $a['team']);
    })();
    app(CurrentWorkspace::class)->set(null);

    $this->post(parse_url($url, PHP_URL_PATH), [
        'name' => 'Newbie', 'password' => 'correct-horse-battery', 'password_confirmation' => 'correct-horse-battery',
    ])->assertRedirect('/user/two-factor-setup');

    $new = User::withoutGlobalScopes()->where('email', 'new@example.test')->firstOrFail();
    expect($new->workspace_id)->toBe($a['workspace']->id)->and($new->company_id)->toBe($a['team']->id);
});

it('pairs a Mac into the workspace of the code\'s owner, whoever asks', function () {
    $a = acme();
    $code = (function () use ($a) {
        app(CurrentWorkspace::class)->set($a['workspace']);

        return PairingCodes::generate($a['admin']);
    })();
    app(CurrentWorkspace::class)->set(null);

    $this->postJson('/api/v1/pair', ['code' => $code, 'device_name' => 'Ada MBP'])->assertCreated();

    $device = Device::withoutGlobalScopes()->where('name', 'Ada MBP')->firstOrFail();
    expect($device->workspace_id)->toBe($a['workspace']->id);
});

it('keeps the Jam link and now-playing cache per office', function () {
    $a = acme();
    $rita = homeAdmin();
    $this->actingAs($rita)->put('/admin/music', ['url' => 'https://open.spotify.com/socialsession/demo'])->assertRedirect();

    expect(feedAs($rita)['music']['url'])->toBe('https://open.spotify.com/socialsession/demo')
        ->and(feedAs($a['admin'])['music'])->toBeNull()
        ->and(OfficeSetting::withoutGlobalScopes()->where('key', 'music')->count())->toBe(1);

    app(CurrentWorkspace::class)->set($a['workspace']);
    $acmeKey = NowPlaying::key(NowPlaying::CACHE_KEY);
    app(CurrentWorkspace::class)->set(Workspace::where('slug', 'initech')->first());
    expect(NowPlaying::key(NowPlaying::CACHE_KEY))->not->toBe($acmeKey);
});

it('fails closed: workspace data cannot be read or written with no workspace', function () {
    acme();
    $this->withoutWorkspaceFallback();

    expect(fn () => Agent::count())->toThrow(MissingWorkspace::class)
        ->and(fn () => Company::count())->toThrow(MissingWorkspace::class)
        ->and(fn () => OfficeSetting::get('music'))->toThrow(MissingWorkspace::class)
        ->and(fn () => PairingCode::count())->toThrow(MissingWorkspace::class)
        ->and(fn () => Invitation::count())->toThrow(MissingWorkspace::class)
        ->and(fn () => Company::forceCreate(['name' => 'X', 'slug' => 'x', 'accent' => '#000000']))->toThrow(MissingWorkspace::class)
        // Identity lookups still work before sign-in (login, account recovery, device tokens).
        ->and(User::where('name', 'Ada Acme')->exists())->toBeTrue()
        ->and(app(CurrentWorkspace::class)->acrossAll(fn () => Agent::count()))->toBe(1);
});

it('prunes stale data in every workspace', function () {
    $a = acme();
    app(CurrentWorkspace::class)->acrossAll(fn () => Agent::query()->update(['gone_at' => now()->subDays(2)]));

    $this->artisan('office:prune')->assertSuccessful();

    expect(Agent::withoutGlobalScopes()->count())->toBe(0);
});

/*
 * Every route must be reviewed for workspace isolation. Adding a route fails this test until it is
 * listed here, with an isolation test above if it reads or changes workspace data.
 */
it('has reviewed every route for isolation', function () {
    $reviewed = [
        // Workspace data, covered above.
        '/', '2d', 'api/v1/office', 'api/v1/report', 'api/v1/pair', 'api/v1/agents/{agent}/park', 'api/v1/agents/{agent}/unpark',
        'admin/people', 'admin/invites', 'admin/invites/{invitation}', 'admin/people/{user}', 'admin/people/{user}/name', 'admin/people/{user}/reset-link',
        'admin/people/{user}/reset-2fa', 'admin/devices/{device}', 'admin/music', 'admin/music/spotify',
        'admin/music/spotify/connect', 'admin/music/spotify/callback', 'music/qr.svg', 'invite/{token}',
        'settings/macs', 'settings/macs/{device}', 'history', 'leaderboard',
        // Office settings: own workspace only (OfficeSettingsTest, below).
        'admin/office', 'admin/office/transfer', 'admin/teams', 'admin/teams/{team}', 'admin/people/{user}/admin',
        'admin/people/{user}/team',
        // Email confirmation (own user only).
        'email/verify', 'email/verify/{id}/{hash}', 'email/verification-notification',
        // Own user only (no other rows): profile, avatar, connect codes, helper download.
        'settings/profile', 'settings/recovery-codes', 'settings/recovery-codes/regenerate', 'user/password', 'settings/avatar', 'connect', 'connect/code', 'connect/status', 'download/helper.zip',
        // Auth and framework.
        'login', 'logout', 'forgot-password', 'reset-password', 'reset-password/{token}', 'two-factor-challenge',
        'user/confirm-password', 'user/confirmed-password-status', 'user/confirmed-two-factor-authentication',
        'user/two-factor-authentication', 'user/two-factor-qr-code', 'user/two-factor-recovery-codes',
        'user/two-factor-secret-key', 'user/two-factor-setup', 'sanctum/csrf-cookie', 'storage/{path}', 'up', 'demo-login',
    ];

    $uris = collect(Route::getRoutes()->getRoutes())->map->uri()->unique()->values();

    expect($uris->diff($reviewed)->values()->all())->toBe([]);
});

it('never lets an admin remove the office owner', function () {
    $owner = homeAdmin();
    Workspace::where('slug', 'initech')->update(['owner_id' => $owner->id]);

    $this->actingAs(homeAdmin())->delete("/admin/people/{$owner->id}")->assertRedirect()->assertSessionHas('error');

    expect($owner->fresh())->not->toBeNull();
});

it('404s office-settings actions aimed at another office\'s teams and people', function () {
    $a = acme();
    $rita = homeAdmin();

    $this->actingAs($rita)->patch("/admin/teams/{$a['team']->id}", ['name' => 'Hacked', 'accent' => '#75e6e2'])->assertNotFound();
    $this->actingAs($rita)->delete("/admin/teams/{$a['team']->id}")->assertNotFound();
    $this->actingAs($rita)->patch("/admin/people/{$a['admin']->id}/admin", ['admin' => 0])->assertNotFound();
    $this->actingAs($rita)->patch("/admin/people/{$a['admin']->id}/team", ['company_id' => Company::first()->id])->assertNotFound();
    Workspace::where('slug', 'initech')->update(['owner_id' => $rita->id]);
    $this->actingAs($rita->fresh())->post('/admin/office/transfer', ['user_id' => $a['admin']->id])->assertSessionHasErrors('user_id');

    expect(Company::withoutGlobalScopes()->find($a['team']->id)->name)->toBe('Acme')
        ->and($a['admin']->fresh()->is_admin)->toBeTrue();
});

it('keeps another office\'s team out of the move-to-team choice', function () {
    $a = acme();
    $rita = homeAdmin();
    $other = User::factory()->withTwoFactor()->create();

    $this->actingAs($rita)->patch("/admin/people/{$other->id}/team", ['company_id' => $a['team']->id])->assertSessionHasErrors('company_id');
});
