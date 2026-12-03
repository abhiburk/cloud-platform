<?php

declare(strict_types=1);

namespace Modules\Support\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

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
        $mail = (new MailMessage)->subject($this->subject)->line($this->line);
        if ($this->quote !== null) {
            $mail->line('> '.$this->quote);
        }

        return $mail->action('Open the ticket', $this->url);
    }
}
