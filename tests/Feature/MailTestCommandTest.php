<?php

use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;

it('sends a test email to the given address', function () {
    config(['mail.default' => 'array']);
    Event::fake([MessageSent::class]);

    $this->artisan('office:mail-test')
        ->expectsQuestion('Send a test email to', 'someone@example.test')
        ->assertSuccessful();

    Event::assertDispatched(MessageSent::class, fn ($e) => $e->message->getTo()[0]->getAddress() === 'someone@example.test');
});

it('rejects an invalid address', function () {
    $this->artisan('office:mail-test')
        ->expectsQuestion('Send a test email to', 'not-an-email')
        ->assertFailed();
});
