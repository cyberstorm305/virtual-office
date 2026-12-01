<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('ships the favicon files', function () {
    foreach (['favicon.svg', 'favicon-32.png', 'apple-touch-icon.png', 'favicon.ico'] as $file) {
        expect(file_exists(public_path($file)))->toBeTrue("missing public/$file");
    }
    expect(file_get_contents(public_path('favicon.svg')))->toStartWith('<svg')->toContain('#0a1c26')
        ->and(getimagesize(public_path('favicon-32.png'))[0])->toBe(32)
        ->and(getimagesize(public_path('apple-touch-icon.png'))[0])->toBe(180);
});

it('references the favicon on the login, office and settings pages', function () {
    $links = ['<link rel="icon" type="image/svg+xml" href="/favicon.svg">', 'href="/favicon-32.png"', '<link rel="apple-touch-icon" href="/apple-touch-icon.png">'];

    $login = $this->get('/login')->assertOk()->getContent();
    $user = member();
    pairedDevice($user);   // without a Mac the office redirects to /connect
    $office = $this->actingAs($user)->get(route('office'))->assertOk()->getContent();
    $avatar = $this->actingAs($user)->get(route('settings.avatar'))->assertOk()->getContent();

    foreach ([$login, $office, $avatar] as $html) {
        foreach ($links as $link) {
            expect($html)->toContain($link);
        }
    }
});
