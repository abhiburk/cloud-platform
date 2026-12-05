<?php

declare(strict_types=1);

namespace Modules\Support\Application;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Compute\Domain\Machine;
use Modules\Organizations\Domain\Organization;
use Modules\Support\Domain\Attachment;
use Modules\Support\Domain\Message;
use Modules\Support\Domain\Ticket;

/**
 * Support tickets from the customer's side (docs/SUPPORT.md): open one, reply, mark it resolved. A reply reopens a
 * resolved ticket and makes it staff's turn again. Files go to the private disk, read only through the API.
 */
final readonly class Tickets
{
    public const string DISK = 'local';

    public function __construct(private ResponseTargets $targets, private SupportNotices $notices) {}

    /**
     * @param  array{subject: string, category: string, priority: string, body: string, machine_id?: string|null, reference?: string|null}  $input
     * @param  list<UploadedFile>  $files
     */
    public function open(Organization $organization, User $user, array $input, array $files): Ticket
    {
        [$type, $id, $label] = $this->about($organization, $input);

        $ticket = DB::transaction(function () use ($organization, $user, $input, $files, $type, $id, $label): Ticket {
            $number = (int) DB::selectOne("SELECT nextval('support_ticket_number_seq') AS n")->n;
            $ticket = Ticket::query()->create(['organization_id' => $organization->id, 'number' => $number, 'subject' => $input['subject'], 'category' => $input['category'],
                'priority' => $input['priority'], 'status' => 'open', 'resource_type' => $type, 'resource_id' => $id, 'resource_label' => $label, 'created_by' => $user->id,
                'last_message_at' => now(), 'last_message_by' => 'customer']);
            $this->message($ticket, $user, $input['body'], $files);
            $this->targets->start($ticket);
            $ticket->save();

            return $ticket;
        });
        $this->notices->opened($ticket, $ticket->messages()->sole());

        return $ticket;
    }

    /** @param  list<UploadedFile>  $files */
    public function reply(Ticket $ticket, User $user, string $body, array $files): Message
    {
        $message = DB::transaction(function () use ($ticket, $user, $body, $files): Message {
            $message = $this->message($ticket, $user, $body, $files);
            // The customer answered (or came back to a resolved ticket): staff's turn.
            $ticket->forceFill(['status' => 'open', 'resolved_at' => null, 'last_message_at' => $message->created_at, 'last_message_by' => 'customer']);
            // Already our turn: the clock keeps running from their earlier message; else it starts now.
            if ($ticket->respond_by === null) {
                $this->targets->start($ticket, $message->created_at);
            }
            $ticket->save();

            return $message;
        });
        $this->notices->customerReplied($ticket, $message);

        return $message;
    }

    public function resolve(Ticket $ticket): Ticket
    {
        if ($ticket->status !== 'resolved') {
            $ticket->forceFill(['status' => 'resolved', 'resolved_at' => now()]);
            $this->targets->stop($ticket);
            $ticket->save();
        }

        return $ticket;
    }

    /**
     * What the ticket is about: one of the organization's machines, a reference typed in (an invoice number), or nothing.
     *
     * @param  array{machine_id?: string|null, reference?: string|null}  $input
     * @return array{0: string|null, 1: string|null, 2: string|null}
     */
    private function about(Organization $organization, array $input): array
    {
        if (($input['machine_id'] ?? null) !== null) {
            $machine = Machine::query()->where('organization_id', $organization->id)->find($input['machine_id'])
                ?? throw ValidationException::withMessages(['machine_id' => 'Choose one of your machines.']);

            return ['machine', $machine->id, $machine->name];
        }
        $reference = trim((string) ($input['reference'] ?? ''));

        return $reference === '' ? [null, null, null] : ['reference', null, mb_substr($reference, 0, 120)];
    }

    /** @param  list<UploadedFile>  $files */
    private function message(Ticket $ticket, User $user, string $body, array $files): Message
    {
        $message = Message::query()->create(['ticket_id' => $ticket->id, 'author_type' => 'customer', 'user_id' => $user->id, 'author_name' => $user->name,
            'body' => $body, 'internal' => false, 'created_at' => now()]);
        foreach ($files as $file) {
            $path = $file->storeAs("support/{$ticket->id}", Str::uuid7().'.'.($file->guessExtension() ?? 'bin'), self::DISK);
            if ($path === false) {
                throw ValidationException::withMessages(['files' => 'A file couldn\'t be saved. Try again.']);
            }
            Attachment::query()->create(['message_id' => $message->id, 'path' => $path, 'name' => mb_substr($file->getClientOriginalName(), 0, 200),
                'mime' => (string) $file->getMimeType(), 'size' => (int) $file->getSize(), 'created_at' => now()]);
        }

        return $message;
    }

    /** @return array<string, mixed> a ticket in lists */
    public static function summary(Ticket $ticket, ?string $preview = null): array
    {
        return ['id' => $ticket->id, 'number' => $ticket->reference(), 'subject' => $ticket->subject, 'category' => $ticket->category, 'priority' => $ticket->priority,
            'status' => $ticket->status, 'about' => $ticket->resource_type === null ? null : ['type' => $ticket->resource_type, 'id' => $ticket->resource_id, 'label' => $ticket->resource_label],
            'last_message_at' => $ticket->last_message_at->toIso8601ZuluString(), 'last_message_by' => $ticket->last_message_by, 'preview' => $preview,
            'resolved_at' => $ticket->resolved_at?->toIso8601ZuluString(), 'created_at' => $ticket->created_at->toIso8601ZuluString(),
            // Response target (§3): when we answer by, and what was promised.
            'respond_by' => $ticket->respond_by?->toIso8601ZuluString(), 'first_response_at' => $ticket->first_response_at?->toIso8601ZuluString(),
            'target' => $ticket->target_minutes === null ? null : ['plan' => $ticket->target_plan, 'minutes' => $ticket->target_minutes,
                'text' => ResponseTargets::describe($ticket->target_minutes, $ticket->target_around_the_clock)]];
    }

    /** @return array<string, mixed> a ticket with its conversation (internal notes left out) */
    public static function full(Ticket $ticket): array
    {
        $messages = $ticket->messages()->with('attachments')->where('internal', false)->orderBy('created_at')->orderBy('id')->get();

        return [...self::summary($ticket), 'messages' => array_values($messages->map(static fn (Message $m): array => [
            'id' => $m->id, 'from' => $m->author_type, 'author' => $m->author_name, 'body' => $m->body,
            // Staff write Markdown: the safe HTML to show (customers write plain text: null).
            'body_html' => $m->author_type === 'customer' ? null : Message::html($m->body), 'created_at' => $m->created_at->toIso8601ZuluString(),
            'attachments' => array_values($m->attachments->map(static fn (Attachment $a): array => ['id' => $a->id, 'name' => $a->name, 'mime' => $a->mime, 'size' => $a->size])->all()),
        ])->all())];
    }
}
