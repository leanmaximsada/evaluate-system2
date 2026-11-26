<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

class MailTest extends Command
{
    protected $signature = 'mail:test {to : The address to send a test email to}';

    protected $description = 'Send a test email and show the mail settings in use';

    public function handle(): int
    {
        $this->line('Mailer:  '.config('mail.default'));
        $this->line('Host:    '.config('mail.mailers.'.config('mail.default').'.host'));
        $this->line('Port:    '.config('mail.mailers.'.config('mail.default').'.port'));
        $this->line('From:    '.config('mail.from.address'));

        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            $this->warn('This mailer does not send real email. Set MAIL_MAILER=smtp in .env, then run php artisan config:clear.');
        }

        try {
            Mail::raw('If you can read this, sending email works.', fn ($message) => $message->to($this->argument('to'))->subject('Evaluation System test'));
        } catch (Throwable $e) {
            $this->error('Sending failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('The mail server accepted the message. Check the inbox and the spam folder.');

        return self::SUCCESS;
    }
}