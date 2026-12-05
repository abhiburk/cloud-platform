<?php

declare(strict_types=1);

namespace Modules\Billing\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Billing\Domain\KycCheck;
use Modules\Notifications\Application\EmailTemplates;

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
        $vars = ['organization' => $this->organization, 'name' => $notifiable instanceof Model ? (string) ($notifiable->getAttributes()['name'] ?? '') : '', 'reason' => (string) $this->check->note];

        return EmailTemplates::mail($this->check->status === 'verified' ? 'billing.identity_confirmed' : 'billing.identity_rejected', $vars,
            ['Continue setup', rtrim((string) config('app.frontend_url'), '/').'/onboarding']);
    }
}
