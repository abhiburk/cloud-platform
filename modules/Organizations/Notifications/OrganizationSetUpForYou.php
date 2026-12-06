<?php

declare(strict_types=1);

namespace Modules\Organizations\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Notifications\Application\EmailTemplates;

/**
 * Staff set up an organization for this person: someone new gets a link to choose their password (a password reset
 * link: it also confirms their email address), someone with an account a note to sign in.
 */
final class OrganizationSetUpForYou extends Notification
{
    use Queueable;

    public function __construct(private readonly string $organization, private readonly ?string $passwordToken) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $portal = rtrim((string) config('app.frontend_url'), '/');
        $email = (string) ($notifiable->email ?? '');
        $vars = ['organization' => $this->organization, 'name' => (string) ($notifiable->name ?? ''), 'email' => $email];
        if ($this->passwordToken === null) {
            return EmailTemplates::mail('account.organization_created', $vars, ['Sign in', "{$portal}/sign-in"]);
        }

        return EmailTemplates::mail('account.created_by_staff', [...$vars, 'expires_minutes' => (string) config('auth.passwords.users.expire', 60)],
            ['Choose your password', "{$portal}/reset-password?token={$this->passwordToken}&email=".urlencode($email)]);
    }
}
