<?php

namespace App\Notifications;

use App\Models\Engagement;
use App\Services\Engage\AuditTrail;
use App\Support\Engage\Actor;
use App\Support\Engage\MailText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * One notification for everything that happens in an engagement. The email names the engagement and what
 * happened, and links to it; it never carries clause text, comments or any document content.
 */
class EngagementNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    /** A notice about an engagement that was since deleted is dropped, not retried. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly Engagement $engagement,
        public readonly string $type,
        public readonly string $message,
        public readonly string $url,
        public readonly ?string $actionLabel = null,
        public readonly bool $emailOnly = false,
        public readonly bool $databaseOnly = false,
    ) {}

    public function via(object $notifiable): array
    {
        // Outside parties have no account: a mail-only route notifiable.
        if ($this->databaseOnly) {
            return method_exists($notifiable, 'notifications') ? ['database'] : [];
        }
        if ($this->emailOnly || ! method_exists($notifiable, 'notifications')) {
            return ['mail'];
        }

        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->message.' · '.$this->engagement->reference)
            ->greeting('Hello,')
            ->line($this->message)
            ->line('Engagement: **'.MailText::plain($this->engagement->title).'** ('.$this->engagement->reference.')')
            ->action($this->actionLabel ?? 'Open the engagement', $this->url)
            ->line($this->emailOnly
                ? 'For your security, the link opens a page that asks for a one-time code sent to this address. If you were not expecting this, you can ignore the message.'
                : 'The link opens Dot.Engage, where you are asked to sign in if you are not already.');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => $this->type,
            'engagement_id' => $this->engagement->id,
            'engagement_reference' => $this->engagement->reference,
            'engagement_title' => $this->engagement->title,
            'message' => $this->message,
            'url' => $this->url,
        ];
    }

    /**
     * Every try failed. The sender must not believe the email arrived: the failure goes into the engagement's history
     * and the owner is told in the app (database only, so a broken mail server cannot loop) (EA-3, E-04).
     */
    public function failed(\Throwable $e): void
    {
        if ($this->type === 'delivery_failed') {
            return;
        }
        try {
            app(AuditTrail::class)->record($this->engagement, 'notice.delivery_failed', Actor::system('mailer'), null, ['type' => $this->type, 'error' => mb_substr($e->getMessage(), 0, 160)]);
            $this->engagement->owner?->notifyNow(new self(
                $this->engagement, 'delivery_failed', 'An email about "'.$this->message.'" could not be delivered',
                route('engagements.activity', $this->engagement), 'See the history', databaseOnly: true,
            ));
        } catch (\Throwable $inner) {
            report($inner);
        }
    }
}
