<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

class MailTest extends Command
{
    protected $signature = 'office:mail-test';

    protected $description = 'Send a test email through the configured mailer (asks for the address).';

    public function handle(): int
    {
        $to = trim((string) $this->ask('Send a test email to'));
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $this->error('That is not a valid email address.');

            return self::FAILURE;
        }

        try {
            Mail::raw(
                'This is a test email from '.config('app.name').".\n\nIf you can read this, invites and password resets will be delivered.",
                fn ($m) => $m->to($to)->subject(config('app.name').': test email')
            );
        } catch (Throwable $e) {
            $this->error('Sending failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Sent via the "'.config('mail.default').'" mailer. Check the inbox (and Postmark activity).');

        return self::SUCCESS;
    }
}
