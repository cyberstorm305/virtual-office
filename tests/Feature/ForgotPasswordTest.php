<?php

use App\Http\Responses\GenericPasswordResetLinkResponse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

const NO_MAIL = "Email isn't set up on this office. Ask an admin for a reset link.";

it('tells people to ask an admin when email is off, with no form and no fake "on its way"', function () {
    config(['office.mail_enabled' => false]);

    $this->get('/forgot-password')->assertOk()
        ->assertSee(NO_MAIL)
        ->assertDontSee('We will email you a reset link')
        ->assertDontSee('action="/forgot-password"', false);

    $this->get('/login')->assertOk()->assertSee('Forgot password? Ask an admin for a reset link');
});

it('sends nothing and says so when someone posts the form while email is off', function () {
    config(['office.mail_enabled' => false]);
    Notification::fake();
    $user = User::factory()->create(['email' => 'locked@example.test']);

    $this->from('/forgot-password')->post('/forgot-password', ['email' => 'locked@example.test'])
        ->assertRedirect('/forgot-password')
        ->assertSessionHas('status', NO_MAIL);

    Notification::assertNothingSent();
    $this->get('/forgot-password')->assertDontSee(GenericPasswordResetLinkResponse::MESSAGE);
});

it('keeps the email form and the generic answer when email is on', function () {
    config(['office.mail_enabled' => true]);
    Notification::fake();
    $user = User::factory()->create(['email' => 'locked@example.test']);

    $this->get('/forgot-password')->assertOk()
        ->assertSee('We will email you a reset link')
        ->assertSee('action="/forgot-password"', false)
        ->assertDontSee(NO_MAIL);
    $this->get('/login')->assertOk()->assertSee('Forgot password?')->assertDontSee('Ask an admin for a reset link');

    $this->from('/forgot-password')->post('/forgot-password', ['email' => 'locked@example.test'])
        ->assertSessionHas('status', GenericPasswordResetLinkResponse::MESSAGE);
    Notification::assertSentTo($user, \Illuminate\Auth\Notifications\ResetPassword::class);
});
