<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// Reset emails only go out when office mail is on (ForgotPasswordTest covers it off).
beforeEach(fn () => config(['office.mail_enabled' => true]));

/** Every reset-password link in the emails the array mailer has sent so far. */
function sentResetLinks(): array
{
    $bodies = collect(app('mailer')->getSymfonyTransport()->messages())
        ->map(fn ($sent) => (string) $sent->getOriginalMessage()->getTextBody())
        ->implode("\n");
    preg_match_all('~https?://[^\s\]\)"]+/reset-password/[^\s\]\)"]+~', $bodies, $m);

    return array_values(array_unique($m[0]));
}

it('builds the emailed reset link from APP_URL, never from a forged Host header', function (array $server) {
    User::factory()->create(['email' => 'victim@example.test']);

    $this->withServerVariables($server)
        ->post('http://evil.example/forgot-password', ['email' => 'victim@example.test'])
        ->assertRedirect();

    $links = sentResetLinks();
    $root = rtrim(config('app.url'), '/');

    expect($links)->not->toBeEmpty();
    foreach ($links as $link) {
        expect($link)->toStartWith($root.'/reset-password/')->not->toContain('evil.example');
    }
})->with([
    'Host' => [['HTTP_HOST' => 'evil.example']],
    'X-Forwarded-Host' => [['HTTP_HOST' => 'evil.example', 'HTTP_X_FORWARDED_HOST' => 'evil.example']],
]);
