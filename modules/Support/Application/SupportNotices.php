<?php

declare(strict_types=1);

namespace Modules\Support\Application;

use App\Models\Staff;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Organization;
use Modules\Support\Domain\Message;
use Modules\Support\Domain\Ticket;
use Modules\Support\Notifications\StaffTicketNotice;

/**
 * Who hears about a ticket (docs/SUPPORT.md §5). The customer who opened it (else the organization's members) hears of
 * staff replies and of staff resolving it, in the inbox and by email (category Support, which they can turn off).
 * Staff hear by email of new tickets and customer replies (the assignee, else every active staff member) and of
 * targets about to be missed.
 */
final readonly class SupportNotices
{
    public function __construct(private Notifier $notifier) {}

    public function staffReplied(Ticket $ticket, Message $message): void
    {
        $this->toCustomer($ticket, "{$ticket->reference()}: {$message->author_name} replied", self::excerpt(Message::plain($message->body)),
            $ticket->status === 'resolved' ? 'success' : 'info');
    }

    public function resolvedByStaff(Ticket $ticket): void
    {
        $this->toCustomer($ticket, "{$ticket->reference()} is resolved", "\"{$ticket->subject}\" is marked as resolved. Reply any time to open it again.", 'success');
    }

    public function opened(Ticket $ticket, Message $message): void
    {
        $priority = Ticket::PRIORITIES[$ticket->priority];
        $this->toStaff($ticket, "New ticket {$ticket->reference()} ({$priority}): {$ticket->subject}",
            "{$ticket->organization->name} opened a ticket about ".mb_strtolower(Ticket::CATEGORIES[$ticket->category]).'.', self::excerpt($message->body));
    }

    public function customerReplied(Ticket $ticket, Message $message): void
    {
        $this->toStaff($ticket, "{$ticket->reference()}: the customer replied", "{$message->author_name} ({$ticket->organization->name}) replied to \"{$ticket->subject}\".", self::excerpt($message->body));
    }

    public function dueSoon(Ticket $ticket): void
    {
        $this->toStaff($ticket, "{$ticket->reference()} is due soon", "\"{$ticket->subject}\" should be answered by {$this->when($ticket)}.", null);
    }

    public function overdue(Ticket $ticket): void
    {
        $this->toStaff($ticket, "{$ticket->reference()} is overdue", "\"{$ticket->subject}\" was due by {$this->when($ticket)} and is still waiting for an answer.", null);
    }

    /** @param  'info'|'success'  $level */
    private function toCustomer(Ticket $ticket, string $title, string $body, string $level): void
    {
        $message = new PortalMessage(Category::Support, $title, $body, "/support/{$ticket->id}", $level, $ticket->organization_id, template: 'support.update', vars: ['ticket' => $ticket->reference(), 'ticket_subject' => $ticket->subject]);
        $opener = $ticket->created_by === null ? null : User::query()->whereKey($ticket->created_by)->first();
        $opener !== null ? $this->notifier->toUser($opener, $message) : $this->notifier->toMembers(Organization::query()->findOrFail($ticket->organization_id), $message);
    }

    private function toStaff(Ticket $ticket, string $subject, string $line, ?string $quote): void
    {
        $ticket->loadMissing('organization');
        $staff = $ticket->assigned_to !== null ? Staff::query()->whereKey($ticket->assigned_to)->where('is_active', true)->get() : collect();
        if ($staff->isEmpty()) {
            $staff = Staff::query()->where('is_active', true)->get();
        }
        Notification::send($staff, new StaffTicketNotice($subject, $line, $quote, url("/admin/support/tickets/{$ticket->id}")));
    }

    private function when(Ticket $ticket): string
    {
        $hours = ResponseTargets::hours();

        return $ticket->respond_by === null ? 'now' : $ticket->respond_by->setTimezone($hours['timezone'])->format('j M, H:i T');
    }

    private static function excerpt(string $body): string
    {
        $flat = trim((string) preg_replace('/\s+/', ' ', $body));

        return mb_strlen($flat) > 280 ? mb_substr($flat, 0, 279).'…' : $flat;
    }
}
