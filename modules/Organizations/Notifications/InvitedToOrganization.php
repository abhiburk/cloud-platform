<?php

declare(strict_types=1);

namespace Modules\Organizations\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Organizations\Domain\Invitation;

/** The invitation email: who invited, to which organization, with which role, and the link (valid 7 days). */
final class InvitedToOrganization extends Notification
{
    use Queueable;

    public function __construct(private readonly Invitation $invitation, private readonly string $token) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $organization = $this->invitation->organization->name;
        $inviter = $this->invitation->inviter->name ?? 'A teammate';

        return (new MailMessage)
            ->subject("Join {$organization} on ".config('app.name'))
            ->line("{$inviter} invited you to {$organization} as ".$this->invitation->role->label().'.')
            ->action('Accept invitation', rtrim((string) config('app.frontend_url'), '/').'/invitations/'.$this->token)
            ->line('This invitation expires on '.$this->invitation->expires_at->format('j M Y').'. If you did not expect it, you can ignore this email.');
    }
}
