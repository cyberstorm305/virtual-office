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

it('refuses to remove yourself', function () {
    $me = admin();
    $this->actingAs($me)->delete("/admin/people/{$me->id}")->assertStatus(422);
    expect(User::find($me->id))->not->toBeNull();
});

it('allows removing an admin when another admin remains', function () {
    $a = admin();
    $b = admin();
    $this->actingAs($a)->delete("/admin/people/{$b->id}")->assertRedirect('/admin/people');
    expect(User::find($b->id))->toBeNull();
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
