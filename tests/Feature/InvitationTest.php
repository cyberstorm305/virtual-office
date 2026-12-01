<?php

use App\Models\Company;
use App\Models\Invitation;
use App\Models\User;
use App\Notifications\InvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

function homeTeam(): Company
{
    return Company::firstOrCreate(['slug' => 'initech'], ['name' => 'Initech', 'accent' => '#75e6e2']);
}

function acceptPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Sam',
        'password' => 'a-long-password-1',
        'password_confirmation' => 'a-long-password-1',
    ], $overrides);
}

it('accepts a valid invite and logs the person in', function () {
    ['url' => $url] = Invitation::issue('sam@example.test', User::factory()->create(['is_admin' => true]), homeTeam());

    $this->post($url, acceptPayload())->assertRedirect('/user/two-factor-setup');

    expect(User::where('email', 'sam@example.test')->value('name'))->toBe('Sam');
    expect(User::where('email', 'sam@example.test')->value('is_admin'))->toBeFalsy();
    $this->assertAuthenticated();
});

it('shows the accept form with the email read-only', function () {
    ['url' => $url] = Invitation::issue('sam@example.test', User::factory()->create(), homeTeam());

    $this->get($url)->assertOk()->assertSee('sam@example.test')->assertSee('name="password"', false);
});

it('stores only a hash of the token', function () {
    ['invitation' => $invitation, 'url' => $url] = Invitation::issue('h@example.test', User::factory()->create(), homeTeam());
    $token = basename($url);

    expect($invitation->token_hash)->toBe(hash('sha256', $token))->not->toBe($token);
    expect($invitation->expires_at->isSameDay(now()->addDays(7)))->toBeTrue();
});

it('validates the accept form', function () {
    ['url' => $url] = Invitation::issue('v@example.test', User::factory()->create(), homeTeam());

    $this->post($url, acceptPayload(['password' => 'short', 'password_confirmation' => 'short']))
        ->assertSessionHasErrors('password');
    $this->post($url, acceptPayload(['name' => '']))->assertSessionHasErrors('name');
    $this->post($url, acceptPayload(['password_confirmation' => 'different-password-1']))
        ->assertSessionHasErrors('password');
    expect(User::where('email', 'v@example.test')->exists())->toBeFalse();
});

it('refuses an expired invite', function () {
    ['url' => $url] = Invitation::issue('x@example.test', User::factory()->create(), homeTeam());
    $this->travel(7)->days();
    $this->travel(1)->minutes();

    $this->get($url)->assertStatus(410);
    $this->post($url, acceptPayload())->assertStatus(410);
    expect(User::where('email', 'x@example.test')->exists())->toBeFalse();
});

it('refuses a used invite', function () {
    ['url' => $url] = Invitation::issue('u@example.test', User::factory()->create(), homeTeam());

    $this->post($url, acceptPayload())->assertRedirect('/user/two-factor-setup');
    auth()->logout();

    $this->post($url, acceptPayload(['name' => 'Other']))->assertStatus(410);
    $this->get($url)->assertStatus(410);
    expect(User::where('email', 'u@example.test')->count())->toBe(1);
    expect(User::where('email', 'u@example.test')->value('name'))->toBe('Sam');
});

it('refuses an unknown token', function () {
    $this->get(route('invite.show', 'nope'))->assertStatus(410);
});

it('refuses when a user with that email already exists', function () {
    User::factory()->create(['email' => 'dup@example.test']);
    ['url' => $url] = Invitation::issue('dup@example.test', User::factory()->create(), homeTeam());

    $this->post($url, acceptPayload())->assertStatus(410);
    expect(User::where('email', 'dup@example.test')->count())->toBe(1);
});

it('does not email when mail is disabled', function () {
    Notification::fake();
    config(['office.mail_enabled' => false]);

    Invitation::issue('y@example.test', User::factory()->create(), homeTeam());

    Notification::assertNothingSent();
});

it('emails the link when mail is enabled', function () {
    Notification::fake();
    config(['office.mail_enabled' => true]);

    ['url' => $url] = Invitation::issue('z@example.test', User::factory()->create(), homeTeam());

    Notification::assertSentOnDemand(InvitationNotification::class, function ($notification, $channels, $notifiable) use ($url) {
        return $notifiable->routes['mail'] === 'z@example.test' && $notification->url === $url;
    });
});

it('ignores a forged email field and marks the invitation accepted', function () {
    ['invitation' => $invitation, 'url' => $url] = Invitation::issue('real@example.test', User::factory()->create(), homeTeam());

    $this->post($url, acceptPayload(['email' => 'forged@example.test']))->assertRedirect('/user/two-factor-setup');

    expect(User::where('email', 'forged@example.test')->exists())->toBeFalse();
    expect(User::where('email', 'real@example.test')->exists())->toBeTrue();
    expect($invitation->fresh()->accepted_at)->not->toBeNull();
});

it('stores a normalised lowercase email', function () {
    ['invitation' => $invitation] = Invitation::issue('  Mixed@Example.Test ', User::factory()->create(), homeTeam());

    expect($invitation->email)->toBe('mixed@example.test');
});

it('still returns the link when sending the email throws', function () {
    config(['office.mail_enabled' => true]);
    Notification::shouldReceive('route')->andThrow(new RuntimeException('smtp down'));

    ['url' => $url] = Invitation::issue('t@example.test', User::factory()->create(), homeTeam());

    expect($url)->toStartWith('http');
});
