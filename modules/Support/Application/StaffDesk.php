<?php

declare(strict_types=1);

namespace Modules\Support\Application;

use App\Models\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Support\Domain\Attachment;
use Modules\Support\Domain\Message;
use Modules\Support\Domain\SavedReply;
use Modules\Support\Domain\Ticket;

/**
 * Tickets from the staff side (docs/SUPPORT.md §2): answer (the customer's turn, or resolved), add an internal note the
 * customer never sees, assign, and change priority or status. Files arrive already stored on the private disk by the
 * admin form; they are recorded here with the message.
 */
final readonly class StaffDesk
{
    public function __construct(private ResponseTargets $targets, private SupportNotices $notices) {}

    /**
     * @param  array<string, string>  $files  stored path → the name it was uploaded with
     * @param  string  $then  the ticket's status after the answer: waiting_on_customer (default), open, resolved
     */
    public function reply(Ticket $ticket, Staff $staff, string $body, array $files = [], string $then = 'waiting_on_customer'): Message
    {
        if (! in_array($then, ['waiting_on_customer', 'open', 'resolved'], true)) {
            throw ValidationException::withMessages(['then' => 'Choose what happens to the ticket.']);
        }

        $message = DB::transaction(function () use ($ticket, $staff, $body, $files, $then): Message {
            $message = $this->message($ticket, $staff, $body, $files, internal: false);
            $ticket->forceFill(['status' => $then, 'resolved_at' => $then === 'resolved' ? now() : null, 'last_message_at' => $message->created_at, 'last_message_by' => 'staff',
                'assigned_to' => $ticket->assigned_to ?? $staff->id, 'first_response_at' => $ticket->first_response_at ?? $message->created_at]);
            // Answered: the clock stops (kept with us, it starts again for the next answer).
            $then === 'open' ? $this->targets->start($ticket, $message->created_at) : $this->targets->stop($ticket);
            $ticket->save();

            return $message;
        });
        $this->notices->staffReplied($ticket, $message);

        return $message;
    }

    /** @param  array<string, string>  $files */
    public function note(Ticket $ticket, Staff $staff, string $body, array $files = []): Message
    {
        return $this->message($ticket, $staff, $body, $files, internal: true);
    }

    public function assign(Ticket $ticket, ?string $staffId): Ticket
    {
        if ($staffId !== null && ! Staff::query()->whereKey($staffId)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['assigned_to' => 'Choose an active staff member.']);
        }
        $ticket->forceFill(['assigned_to' => $staffId])->save();

        return $ticket;
    }

    /** @param  array{status?: string, priority?: string}  $changes */
    public function update(Ticket $ticket, array $changes): Ticket
    {
        $status = $changes['status'] ?? $ticket->status;
        $priority = $changes['priority'] ?? $ticket->priority;
        if (! isset(Ticket::STATUSES[$status]) || ! isset(Ticket::PRIORITIES[$priority])) {
            throw ValidationException::withMessages(['status' => 'Choose a status and a priority.']);
        }
        $changed = $status !== $ticket->status || $priority !== $ticket->priority;
        $resolving = $status === 'resolved' && $ticket->status !== 'resolved';
        $ticket->forceFill(['status' => $status, 'priority' => $priority,
            'resolved_at' => $status === 'resolved' ? ($ticket->resolved_at ?? now()) : null]);
        // Our turn: the target follows the (new) priority, from the customer's last message; otherwise no clock.
        if ($changed) {
            $status === 'open' ? $this->targets->start($ticket, $ticket->last_message_by === 'customer' ? $ticket->last_message_at : null) : $this->targets->stop($ticket);
        }
        $ticket->save();
        if ($resolving) {
            $this->notices->resolvedByStaff($ticket);
        }

        return $ticket;
    }

    /** A saved reply's text for this ticket: `{{name}}` is the first name of whoever opened it. */
    public static function savedReply(SavedReply $reply, Ticket $ticket): string
    {
        $first = $ticket->messages()->where('author_type', 'customer')->orderBy('created_at')->value('author_name');

        return str_replace('{{name}}', trim(explode(' ', (string) $first)[0]) ?: 'there', $reply->body);
    }

    /** @param  array<string, string>  $files */
    private function message(Ticket $ticket, Staff $staff, string $body, array $files, bool $internal): Message
    {
        $body = trim($body);
        if ($body === '') {
            throw ValidationException::withMessages(['body' => 'Write something first.']);
        }
        $message = Message::query()->create(['ticket_id' => $ticket->id, 'author_type' => 'staff', 'staff_id' => $staff->id, 'author_name' => $staff->name,
            'body' => $body, 'internal' => $internal, 'created_at' => now()]);
        $disk = Storage::disk(Tickets::DISK);
        foreach ($files as $path => $name) {
            if (! str_starts_with($path, "support/{$ticket->id}/") || ! $disk->exists($path)) {
                continue;   // only files the form stored for this ticket
            }
            Attachment::query()->create(['message_id' => $message->id, 'path' => $path, 'name' => mb_substr($name, 0, 200),
                'mime' => (string) ($disk->mimeType($path) ?: 'application/octet-stream'), 'size' => (int) $disk->size($path), 'created_at' => now()]);
        }

        return $message;
    }
}
