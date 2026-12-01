<?php

it('keeps the office itself behind sign-in (guests get the marketing page at /)', fn () => $this->get('/2d')->assertRedirect('/login'));
it('marks every response noindex', fn () => $this->get('/login')->assertHeader('X-Robots-Tag', 'noindex'));
it('marks api responses noindex', fn () => $this->getJson('/api/v1/nothing')->assertHeader('X-Robots-Tag', 'noindex'));
it('disallows all crawlers', fn () => expect(file_get_contents(public_path('robots.txt')))->toContain("Disallow: /\n"));
it('has no public registration', fn () => $this->get('/register')->assertNotFound());
