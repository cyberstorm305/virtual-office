<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('sends the security headers on pages, the API and errors', function (string $method, string $path, bool $signIn) {
    if ($signIn) {
        $this->actingAs(User::factory()->withTwoFactor()->create());
    }

    $response = $this->call($method, $path);

    expect($response->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($response->headers->get('Content-Security-Policy'))->toBe("frame-ancestors 'none'")
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Referrer-Policy'))->toBe('strict-origin-when-cross-origin')
        ->and($response->headers->has('Strict-Transport-Security'))->toBeFalse();
})->with([
    'login page' => ['GET', '/login', false],
    'office' => ['GET', '/', true],
    'admin (403)' => ['GET', '/admin/people', true],
    'api (401)' => ['GET', '/api/v1/office', false],
    'missing page' => ['GET', '/no-such-page', false],
]);

it('adds HSTS only on https requests', function () {
    $this->get('https://localhost/login')
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
});
