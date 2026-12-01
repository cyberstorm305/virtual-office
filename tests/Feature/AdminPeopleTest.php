<?php

use App\Models\Company;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;

uses(RefreshDatabase::class);

function admin(array $attrs = []): User
{
    $user = User::factory()->withTwoFactor()->create($attrs);
    $user->is_admin = true;
    $user->save();

    return $user;
}

function company(string $slug): Company
{
    return Company::where('slug', $slug)->firstOrFail();
}

it('returns 403 for a non-admin on every admin route', function () {
    $member = User::factory()->withTwoFactor()->create();
    $target = User::factory()->create();
    $this->actingAs($member);

    $this->get('/admin/people')->assertForbidden();
    $this->post('/admin/invites', ['email' => 'a@example.test', 'company_id' => company('initech')->id])->assertForbidden();
    $this->delete("/admin/people/{$target->id}")->assertForbidden();
    $this->post("/admin/people/{$target->id}/reset-link")->assertForbidden();
    $this->post("/admin/people/{$target->id}/reset-2fa")->assertForbidden();

    expect(User::find($target->id))->not->toBeNull();
    expect(Invitation::count())->toBe(0);
});

it('redirects guests to login', function () {
    $this->get('/admin/people')->assertRedirect('/login');
});

it('issues an invite with a link and the chosen company', function () {
    $globex = company('globex');
    $this->actingAs(admin())
        ->post('/admin/invites', ['email' => 'New@Example.Test', 'company_id' => $globex->id])
        ->assertRedirect('/admin/people')
        ->assertSessionHas('invite_url');

    $url = session('invite_url');
    auth()->logout();
    $this->flushSession();

    $this->post($url, [
        'name' => 'Newbie', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1',
    ])->assertRedirect('/user/two-factor-setup');

    expect(User::where('email', 'new@example.test')->first()->company_id)->toBe($globex->id);
});

it('validates the invite', function () {
    $this->actingAs(admin())
        ->post('/admin/invites', ['email' => 'nope', 'company_id' => 9999])
        ->assertSessionHasErrors(['email', 'company_id']);
});

it('refuses to invite someone who already has an account', function () {
    User::factory()->create(['email' => 'taken@example.test']);
    $this->actingAs(admin())
        ->from('/admin/people')
        ->post('/admin/invites', ['email' => ' Taken@Example.Test ', 'company_id' => company('initech')->id])
        ->assertRedirect('/admin/people')
        ->assertSessionHasErrors(['email' => 'That person already has an account.']);
    expect(Invitation::count())->toBe(0);
});

function sessionFor(User $user, string $id): void
{
    DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
}

it('signs the person out everywhere on reset link and 2FA reset, leaving others signed in', function (string $action) {
    $target = User::factory()->withTwoFactor()->create();
    $other = User::factory()->create();
    sessionFor($target, 't1');
    sessionFor($target, 't2');
    sessionFor($other, 'o1');

    $this->actingAs(admin())->post("/admin/people/{$target->id}/$action")->assertRedirect('/admin/people');

    expect(DB::table('sessions')->where('user_id', $target->id)->count())->toBe(0)
        ->and(DB::table('sessions')->where('user_id', $other->id)->count())->toBe(1);
})->with(['reset-link', 'reset-2fa']);

it('signs the person out everywhere when they reset their password', function () {
    $target = User::factory()->create(['email' => 'forgot@example.test']);
    sessionFor($target, 't1');
    $token = Password::createToken($target);

    $this->post('/reset-password', [
        'token' => $token, 'email' => 'forgot@example.test',
        'password' => 'a-new-long-password-1', 'password_confirmation' => 'a-new-long-password-1',
    ])->assertSessionHasNoErrors();

    expect(Hash::check('a-new-long-password-1', $target->fresh()->password))->toBeTrue()
        ->and(DB::table('sessions')->where('user_id', $target->id)->count())->toBe(0);
});

it('groups people by company with the accent dot and escapes output', function () {
    User::factory()->create(['name' => 'Rae Initech', 'company_id' => company('initech')->id]);
    User::factory()->create(['name' => '<script>alert(1)</script>', 'company_id' => company('globex')->id]);

    $html = $this->actingAs(admin())->get('/admin/people')->assertOk()->getContent();

    expect($html)->toContain('background: #75e6e2')->toContain('background: #6590a3');
    expect($html)->not->toContain('<script>alert(1)</script>')->toContain('&lt;script&gt;alert(1)&lt;/script&gt;');

    $globexPos = strpos($html, 'Globex</h2>');
    expect(strpos($html, 'Rae Initech'))->toBeLessThan($globexPos);
    expect(strpos($html, '&lt;script&gt;'))->toBeGreaterThan($globexPos);
});

it('removes a person and their sessions', function () {
    $target = User::factory()->create();
    DB::table('sessions')->insert(['id' => 's1', 'user_id' => $target->id, 'payload' => '', 'last_activity' => time()]);

    $this->actingAs(admin())->delete("/admin/people/{$target->id}")->assertRedirect('/admin/people');

    expect(User::find($target->id))->toBeNull();
    expect(DB::table('sessions')->where('user_id', $target->id)->count())->toBe(0);
});

it('refuses to remove yourself, back on the people page with a message', function () {
    $me = admin();
    $this->actingAs($me)->from('/admin/people')->delete("/admin/people/{$me->id}")
        ->assertRedirect('/admin/people')->assertSessionHas('error', 'You cannot remove yourself.');
    expect(User::find($me->id))->not->toBeNull();
    $this->actingAs($me)->get('/admin/people')->assertSee('You cannot remove yourself.');
});

it('lets the owner remove another admin', function () {
    $a = makeOwner(admin());
    $b = admin();
    $this->actingAs($a)->delete("/admin/people/{$b->id}")->assertRedirect('/admin/people');
    expect(User::find($b->id))->toBeNull();
});

it('does not let a plain admin remove another admin', function () {
    makeOwner(admin());
    $a = admin();
    $b = admin();
    sessionFor($b, 'b-session');

    $this->actingAs($a)->from('/admin/people')->delete("/admin/people/{$b->id}")
        ->assertRedirect('/admin/people')->assertSessionHas('error', 'Only the office owner can remove an admin.');

    expect(User::find($b->id))->not->toBeNull()
        ->and(DB::table('sessions')->where('user_id', $b->id)->count())->toBe(1);
    expect($this->actingAs($a)->get('/admin/people')->getContent())
        ->not->toContain('action="'.route('admin.people.destroy', $b).'"');
});

it('creates a reset link that opens the reset form', function () {
    $target = User::factory()->create();

    $this->actingAs(admin())->post("/admin/people/{$target->id}/reset-link")
        ->assertRedirect('/admin/people')->assertSessionHas('reset_url');

    $url = session('reset_url');
    expect($url)->toContain(urlencode($target->email));
    auth()->logout();
    $this->flushSession();
    $this->get($url)->assertOk();
});

it('resets two-factor so the person must set it up again', function () {
    $target = User::factory()->withTwoFactor()->create();

    $this->actingAs(admin())->post("/admin/people/{$target->id}/reset-2fa")->assertRedirect('/admin/people');

    $target->refresh();
    expect($target->two_factor_secret)->toBeNull()
        ->and($target->two_factor_recovery_codes)->toBeNull()
        ->and($target->two_factor_confirmed_at)->toBeNull();

    auth()->logout();
    $this->flushSession();
    $this->actingAs($target)->get('/')->assertRedirect(route('two-factor.setup'));
});

/** Make $user the owner of the test office. */
function makeOwner(User $user): User
{
    \App\Models\Workspace::where('slug', 'initech')->firstOrFail()->forceFill(['owner_id' => $user->id])->save();

    return $user->fresh();
}

/** True when nothing a reset touches has changed for $user. */
function untouched(User $user): bool
{
    $fresh = $user->fresh();

    return $fresh->two_factor_secret !== null && $fresh->two_factor_confirmed_at !== null
        && DB::table('password_reset_tokens')->where('email', $user->email)->doesntExist()
        && DB::table('sessions')->where('user_id', $user->id)->count() === 1;
}

it('does not let an admin reset the owner\'s password or two-factor', function (string $action) {
    $owner = makeOwner(admin());
    sessionFor($owner, 'owner-session');

    $this->actingAs(admin())->post("/admin/people/{$owner->id}/$action")->assertForbidden();

    expect(untouched($owner))->toBeTrue()->and(session('reset_url'))->toBeNull();
})->with(['reset-link', 'reset-2fa']);

it('does not let an admin reset another admin unless they own the office', function (string $action) {
    makeOwner(admin());
    $other = admin();
    sessionFor($other, 'other-session');

    $this->actingAs(admin())->post("/admin/people/{$other->id}/$action")->assertForbidden();

    expect(untouched($other))->toBeTrue();
})->with(['reset-link', 'reset-2fa']);

it('lets the owner reset an admin or a member', function (string $action) {
    $owner = makeOwner(admin());
    $other = admin();
    $member = User::factory()->withTwoFactor()->create();

    $this->actingAs($owner)->post("/admin/people/{$other->id}/$action")->assertRedirect('/admin/people');
    $this->actingAs($owner)->post("/admin/people/{$member->id}/$action")->assertRedirect('/admin/people');
})->with(['reset-link', 'reset-2fa']);

it('does not let the owner reset themselves from the people page', function (string $action) {
    $owner = makeOwner(admin());
    sessionFor($owner, 'owner-session');

    $this->actingAs($owner)->post("/admin/people/{$owner->id}/$action")->assertForbidden();

    expect(untouched($owner))->toBeTrue();
})->with(['reset-link', 'reset-2fa']);

it('only shows the reset buttons for people the viewer may reset', function () {
    $owner = makeOwner(admin(['name' => 'Olive Owner']));
    $other = admin(['name' => 'Ada Admin']);
    $member = User::factory()->create(['name' => 'Mo Member']);

    $html = $this->actingAs($other)->get('/admin/people')->assertOk()->getContent();

    expect($html)->toContain(route('admin.people.reset-link', $member))
        ->not->toContain(route('admin.people.reset-link', $owner))
        ->not->toContain(route('admin.people.reset-2fa', $owner))
        ->not->toContain(route('admin.people.reset-link', $other));

    $html = $this->actingAs($owner)->get('/admin/people')->assertOk()->getContent();
    expect($html)->toContain(route('admin.people.reset-link', $other))
        ->not->toContain(route('admin.people.reset-link', $owner));
});

it('ends remember-me logins too when signing someone out everywhere', function (string $action) {
    $target = User::factory()->withTwoFactor()->create();
    $target->forceFill(['remember_token' => 'old-remember-token'])->save();

    $this->actingAs(admin())->post("/admin/people/{$target->id}/$action")->assertRedirect('/admin/people');

    expect($target->fresh()->remember_token)->not->toBe('old-remember-token')->not->toBeEmpty();
})->with(['reset-link', 'reset-2fa']);

it('rejects an old remember-me cookie after signing someone out everywhere', function () {
    $target = User::factory()->withTwoFactor()->create();
    $target->forceFill(['remember_token' => 'old-remember-token'])->save();

    $target->signOutEverywhere();

    expect(auth()->guard('web')->getProvider()->retrieveByToken($target->id, 'old-remember-token'))->toBeNull();
});

it('lists pending invites, but not used or expired ones', function () {
    $by = admin();
    Invitation::issue('pending@example.test', $by, company('initech'));
    ['invitation' => $used] = Invitation::issue('used@example.test', $by, company('initech'));
    $used->forceFill(['accepted_at' => now()])->save();
    ['invitation' => $old] = Invitation::issue('old@example.test', $by, company('initech'));
    $old->forceFill(['expires_at' => now()->subMinute()])->save();

    $this->actingAs($by)->get('/admin/people')->assertOk()
        ->assertSee('pending@example.test')
        ->assertDontSee('used@example.test')
        ->assertDontSee('old@example.test');
});

it('cancels a pending invite so its link stops working', function () {
    $by = admin();
    ['invitation' => $invitation, 'url' => $url] = Invitation::issue('oops@example.test', $by, company('initech'));

    $this->actingAs($by)->delete("/admin/invites/{$invitation->id}")->assertRedirect('/admin/people');

    expect(Invitation::find($invitation->id))->toBeNull();
    auth()->logout();
    $this->get($url)->assertStatus(410);
});

it('does not let a member cancel invites', function () {
    ['invitation' => $invitation] = Invitation::issue('keep@example.test', admin(), company('initech'));

    $this->actingAs(User::factory()->withTwoFactor()->create())->delete("/admin/invites/{$invitation->id}")->assertForbidden();

    expect(Invitation::find($invitation->id))->not->toBeNull();
});

it('cancels the pending invites of someone who is removed', function () {
    $leaver = admin();
    ['url' => $url] = Invitation::issue('friend@example.test', $leaver, company('initech'));
    ['invitation' => $accepted] = Invitation::issue('joined@example.test', $leaver, company('initech'));
    $accepted->forceFill(['accepted_at' => now()])->save();

    $this->actingAs(makeOwner(admin()))->delete("/admin/people/{$leaver->id}")->assertRedirect('/admin/people');

    expect(Invitation::where('email', 'friend@example.test')->exists())->toBeFalse()
        ->and(Invitation::find($accepted->id))->not->toBeNull();
    auth()->logout();
    $this->get($url)->assertStatus(410);
});

it('only shows Remove where it is allowed: not on your own row or the owner\'s', function () {
    $owner = makeOwner(admin());
    $me = admin();
    $member = User::factory()->withTwoFactor()->create();

    $html = $this->actingAs($me)->get('/admin/people')->assertOk()->getContent();
    expect($html)->toContain('action="'.route('admin.people.destroy', $member).'"')
        ->not->toContain('action="'.route('admin.people.destroy', $me).'"')
        ->not->toContain('action="'.route('admin.people.destroy', $owner).'"');
});

it('hides Reset 2FA for someone whose two-factor is already off', function () {
    $me = admin();
    $with = User::factory()->withTwoFactor()->create();
    $without = User::factory()->create();

    $html = $this->actingAs($me)->get('/admin/people')->assertOk()->getContent();
    expect($html)->toContain(route('admin.people.reset-2fa', $with))
        ->not->toContain(route('admin.people.reset-2fa', $without))
        ->toContain(route('admin.people.reset-link', $without));   // the reset link is still useful
});

it('sends a refused removal of the owner back with a message, not an error page', function () {
    $owner = makeOwner(admin());
    $this->actingAs(admin())->from('/admin/people')->delete("/admin/people/{$owner->id}")
        ->assertRedirect('/admin/people')->assertSessionHas('error', 'You cannot remove the office owner.');
    expect($owner->fresh())->not->toBeNull();
});

it('sends cancelling a used invite back with a message', function () {
    $me = admin();
    $invite = Invitation::issue('used@example.test', $me, company('initech'))['invitation'];
    $invite->forceFill(['accepted_at' => now()])->save();

    $this->actingAs($me)->from('/admin/people')->delete(route('admin.invites.destroy', $invite))
        ->assertRedirect('/admin/people')->assertSessionHas('error', 'That invite has already been used.');
    expect(Invitation::find($invite->id))->not->toBeNull();
});
