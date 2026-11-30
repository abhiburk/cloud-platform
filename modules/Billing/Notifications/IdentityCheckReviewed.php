<?php

declare(strict_types=1);

namespace Modules\Billing\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Billing\Domain\KycCheck;
use Modules\Site\Domain\Brand;

/** The result of an identity check that went to manual review (the screen promised an email). */
final class IdentityCheckReviewed extends Notification
{
    use Queueable;

    public function __construct(private readonly KycCheck $check, private readonly string $organization) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $brand = Brand::current()->name;
        $link = rtrim((string) config('app.frontend_url'), '/').'/onboarding';
        $mail = (new MailMessage)->action('Continue setup', $link);

        return $this->check->status === 'verified'
            ? $mail->subject("Identity confirmed for {$this->organization}")
                ->line("We've confirmed the identity details for {$this->organization}. You can continue setting up billing on {$brand}.")
            : $mail->subject("We couldn't confirm the identity details for {$this->organization}")
                ->line("We couldn't confirm the identity details for {$this->organization}.")
                ->lineIf($this->check->note !== null, 'Reason: '.$this->check->note)
                ->line('You can try again with another method.');
    }
}
