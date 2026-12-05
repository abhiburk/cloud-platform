<?php

declare(strict_types=1);

namespace Modules\Support\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Notifications\Application\EmailTemplates;

/** An email to staff about a ticket: new, answered by the customer, due soon or overdue. */
final class StaffTicketNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $subject, public readonly string $line, public readonly ?string $quote, public readonly string $url) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return EmailTemplates::mail('staff.ticket', ['subject' => $this->subject, 'body' => $this->line, 'quote' => $this->quote === null ? '' : "“{$this->quote}”",
            'name' => $notifiable instanceof Model ? (string) ($notifiable->getAttributes()['name'] ?? '') : ''], ['Open the ticket', $this->url]);
    }
}
