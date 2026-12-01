<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;

uses(RefreshDatabase::class);

it('forces 2FA setup before the office', fn () => $this->actingAs(User::factory()->create())->get('/')->assertRedirect('/user/two-factor-setup'));

it('lets confirmed users in', function () {
    $user = User::factory()->withTwoFactor()->create();
    pairedDevice($user);
    $this->actingAs($user)->get('/')->assertOk();
});

it('asks for a code at login when 2FA is on', function () {
    $u = User::factory()->withTwoFactor()->create(['password' => Hash::make('a-long-password-1')]);
    $this->post('/login', ['email' => $u->email, 'password' => 'a-long-password-1'])->assertRedirect('/two-factor-challenge');
    $this->get('/two-factor-challenge')->assertOk()->assertSee('Two-factor');
});

it('completes the challenge with a valid code', function () {
    $u = User::factory()->withTwoFactor()->create(['password' => Hash::make('a-long-password-1')]);
    $this->post('/login', ['email' => $u->email, 'password' => 'a-long-password-1']);
    $code = (new Google2FA)->getCurrentOtp('JBSWY3DPEHPK3PXP');
    $this->post('/two-factor-challenge', ['code' => $code])->assertRedirect('/');
    $this->assertAuthenticatedAs($u);
});

it('completes the challenge with a recovery code', function () {
    $u = User::factory()->withTwoFactor()->create(['password' => Hash::make('a-long-password-1')]);
    $this->post('/login', ['email' => $u->email, 'password' => 'a-long-password-1']);
    $this->post('/two-factor-challenge', ['recovery_code' => $u->recoveryCodes()[0]])->assertRedirect('/');
    $this->assertAuthenticatedAs($u);
});

it('does not log in an unconfirmed-2FA user via 2FA bypass: login still lands on setup', function () {
    $u = User::factory()->create(['password' => Hash::make('a-long-password-1')]);
    $this->post('/login', ['email' => $u->email, 'password' => 'a-long-password-1']);
    $this->get('/')->assertRedirect('/user/two-factor-setup');
});

it('walks an unconfirmed user through setup', function () {
    $u = User::factory()->create();
    $this->actingAs($u);

    $this->get('/user/two-factor-setup')->assertOk()->assertSee('Set up two-factor');
    $this->post('/user/two-factor-authentication')->assertRedirect();

    $u->refresh();
    expect($u->two_factor_secret)->not->toBeNull()->and($u->two_factor_confirmed_at)->toBeNull();
    $this->get('/user/two-factor-setup')->assertOk()->assertSee('<svg', false)->assertSee($u->recoveryCodes()[0]);
    $this->get('/')->assertRedirect('/user/two-factor-setup');

    $this->post('/user/confirmed-two-factor-authentication', ['code' => '000000'])
        ->assertSessionHasErrorsIn('confirmTwoFactorAuthentication', 'code');
    expect($u->fresh()->two_factor_confirmed_at)->toBeNull();

    $secret = Fortify::currentEncrypter()->decrypt($u->two_factor_secret);
    $this->post('/user/confirmed-two-factor-authentication', ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertRedirect();
    expect($u->fresh()->two_factor_confirmed_at)->not->toBeNull();

    $this->get('/user/two-factor-setup')->assertRedirect('/');
    pairedDevice($u);
    $this->get('/')->assertOk();
});

it('requires login for the setup page', fn () => $this->get('/user/two-factor-setup')->assertRedirect('/login'));

it('renders the login and reset pages', function () {
    $this->get('/login')->assertOk()->assertSee('Forgot password');
    $this->get('/forgot-password')->assertOk();
    $this->get('/reset-password/sometoken?email=a@example.test')->assertOk();
});

it('locks 2FA management once confirmed', function () {
    $u = User::factory()->withTwoFactor()->create();
    $secret = $u->two_factor_secret;
    $codes = $u->two_factor_recovery_codes;
    $this->actingAs($u);

    $this->post('/user/two-factor-authentication', ['force' => 1])->assertRedirect('/');
    $this->postJson('/user/two-factor-authentication', ['force' => 1])->assertForbidden();
    $this->getJson('/user/two-factor-secret-key')->assertForbidden();
    $this->getJson('/user/two-factor-qr-code')->assertForbidden();
    $this->getJson('/user/two-factor-recovery-codes')->assertForbidden();
    $this->postJson('/user/two-factor-recovery-codes')->assertForbidden();
    $this->post('/user/two-factor-recovery-codes')->assertRedirect('/')->assertSessionHas('status');
    $this->postJson('/user/confirmed-two-factor-authentication', ['code' => '123456'])->assertForbidden();
    $this->deleteJson('/user/two-factor-authentication')->assertForbidden();
    $this->delete('/user/two-factor-authentication')->assertRedirect('/');

    $u->refresh();
    expect($u->two_factor_secret)->toBe($secret)
        ->and($u->two_factor_recovery_codes)->toBe($codes)
        ->and($u->two_factor_confirmed_at)->not->toBeNull();
});

it('does not challenge a user whose 2FA is enabled but unconfirmed', function () {
    $u = User::factory()->withTwoFactor()->create(['two_factor_confirmed_at' => null, 'password' => Hash::make('a-long-password-1')]);
    $this->post('/login', ['email' => $u->email, 'password' => 'a-long-password-1'])->assertRedirect('/');
    $this->get('/')->assertRedirect('/user/two-factor-setup');
});

it('answers JSON requests from unconfirmed users with 403', fn () => $this->actingAs(User::factory()->create())->getJson('/')->assertForbidden());

it('gives the same forgot-password answer for unknown and known emails', function () {
    config(['office.mail_enabled' => true]);
    Notification::fake();
    $known = User::factory()->create();
    $a = $this->from('/forgot-password')->post('/forgot-password', ['email' => $known->email]);
    $b = $this->from('/forgot-password')->post('/forgot-password', ['email' => 'nobody@example.test']);
    $a->assertSessionHas('status', 'If that email has an account, a reset link is on its way.')->assertSessionHasNoErrors();
    $b->assertSessionHas('status', 'If that email has an account, a reset link is on its way.')->assertSessionHasNoErrors();
});

it('throttles forgot-password per IP', function () {
    foreach (range(1, 5) as $i) {
        $this->post('/forgot-password', ['email' => "x{$i}@example.test"])->assertRedirect();
    }
    $this->post('/forgot-password', ['email' => 'x@example.test'])->assertStatus(429);
});
