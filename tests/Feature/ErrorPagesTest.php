<?php

use App\Models\OfficeSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** The branded auth-layout card, not Laravel's stock "404 | Not Found" page. */
function assertBrandedPage($response): void
{
    $response->assertSee('<meta name="viewport"', false)
        ->assertSee('<main class="card">', false)
        ->assertSee(config('app.name'))
        ->assertSee('prefers-color-scheme: dark', false)
        ->assertDontSee('<div class="ml-4 text-lg text-gray-500 uppercase tracking-wider">', false);
}

it('shows a branded invite page with a next step for a bad or used invite link', function () {
    $response = $this->get(route('invite.show', 'nope'))->assertStatus(410);
    assertBrandedPage($response);
    $response->assertSee('This invitation is invalid, expired or already used.')
        ->assertSee('Ask your admin for a new invite')
        ->assertSee('href="'.route('login').'"', false);
});

it('renders branded 404 and 403 pages with a way back to the office', function () {
    $r404 = $this->get('/no-such-page')->assertNotFound();
    assertBrandedPage($r404);
    $r404->assertSee('Back to the office')->assertSee('href="'.route('office').'"', false);

    $r403 = $this->actingAs(member())->get('/admin/people')->assertForbidden();
    assertBrandedPage($r403);
    $r403->assertSee('Back to the office');
});

it('has a branded page for every error status we can show', function (int $status, string $words) {
    $html = view("errors.$status", ['exception' => new Symfony\Component\HttpKernel\Exception\HttpException($status)])->render();
    expect($html)->toContain('<main class="card">')
        ->toContain('Back to the office')
        ->toContain($words);
})->with([
    [403, 'not allowed'],
    [404, 'find that page'],
    [419, 'page expired'],
    [429, 'Too many requests'],
    [500, 'went wrong'],
    [503, 'back soon'],
]);

it('explains a turned-off leaderboard instead of a bare 404', function () {
    $me = member();
    OfficeSetting::put('leaderboard', ['enabled' => false]);

    $response = $this->actingAs($me)->get('/leaderboard')->assertNotFound();
    assertBrandedPage($response);
    $response->assertSee('The leaderboard is turned off');
});
