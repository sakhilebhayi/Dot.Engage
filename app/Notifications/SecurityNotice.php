<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Account security emails (EA-3, E-05). Always sent, never subject to preferences: a person must hear when their
 * password, two-factor sign-in or email address changes. Direct and plain, with no marketing.
 */
class SecurityNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    private const COPY = [
        'password_changed' => ['Your Dot.Engage password was changed', 'The password for your Dot.Engage account was just changed.'],
        'password_reset' => ['Your Dot.Engage password was reset', 'The password for your Dot.Engage account was just reset using a reset link.'],
        'two_factor_enabled' => ['Two-factor sign-in was turned on', 'Two-factor sign-in was turned on for your Dot.Engage account.'],
        'two_factor_disabled' => ['Two-factor sign-in was turned off', 'Two-factor sign-in was turned off for your Dot.Engage account. Your account is now protected by your password alone.'],
        'email_changed' => ['Your Dot.Engage email address was changed', 'The email address on your Dot.Engage account was changed away from this address. Messages about your engagements now go to the new address.'],
    ];

    public function __construct(public readonly string $event, public readonly string $name = '') {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        [$subject, $line] = self::COPY[$this->event] ?? ['Security change on your Dot.Engage account', 'A security setting on your Dot.Engage account changed.'];

        return (new MailMessage)
            ->subject($subject)
            ->greeting($this->name !== '' ? 'Hello '.$this->name.',' : 'Hello,')
            ->line($line)
            ->line('Time: '.now()->utc()->format('j M Y H:i').' UTC.')
            ->line('If this was you, there is nothing to do. If it was not, reset your password straight away and email privacy@infodot.co.za.');
    }
}
