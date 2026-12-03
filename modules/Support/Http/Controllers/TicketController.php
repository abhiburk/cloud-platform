<?php

declare(strict_types=1);

namespace Modules\Support\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Http\Membership;
use Modules\Support\Application\ResponseTargets;
use Modules\Support\Application\Tickets;
use Modules\Support\Domain\Attachment;
use Modules\Support\Domain\Message;
use Modules\Support\Domain\Ticket;
use Modules\Support\Http\Requests\ReplyRequest;
use Modules\Support\Http\Requests\TicketRequest;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** An organization's support tickets (docs/SUPPORT.md). Every member can open, read and answer them. */
final class TicketController
{
    public function __construct(private Tickets $tickets, private ResponseTargets $targets) {}

    /** Newest activity first; `status` open (ours or theirs), waiting_on_customer, resolved; `q` searches subject and number. */
    public function index(Request $request, Organization $organization): JsonResponse
    {
        $this->member($request, $organization);
        $request->validate(['status' => ['nullable', 'in:active,open,waiting_on_customer,resolved'], 'q' => ['nullable', 'string', 'max:100']]);
        $base = Ticket::query()->where('organization_id', $organization->id);
        $q = trim($request->string('q')->toString());
        $search = static fn ($query) => $q === '' ? $query : $query->where(fn ($w) => $w->where('subject', 'ilike', '%'.addcslashes($q, '%_\\').'%')
            ->orWhere('number', (int) preg_replace('/\D/', '', $q) ?: -1));
        $status = $request->string('status', 'active')->toString();
        $list = $search(clone $base)->when($status === 'active', fn ($w) => $w->whereIn('status', ['open', 'waiting_on_customer']))
            ->when($status !== 'active', fn ($w) => $w->where('status', $status))->orderByDesc('last_message_at')->limit(100)->get();
        // The latest visible message of each, as a one-line preview.
        $previews = Message::query()->whereIn('ticket_id', $list->modelKeys())->where('internal', false)->orderByDesc('created_at')->get()->unique('ticket_id')
            ->mapWithKeys(static fn (Message $m): array => [$m->ticket_id => ($m->author_type === 'staff' ? $m->author_name : 'You').': '.mb_substr(preg_replace('/\s+/', ' ', $m->body) ?? '', 0, 140)]);
        $counts = (clone $base)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        // The organization's plan and how soon we answer, by priority (§3).
        $target = $this->targets->for($organization->id);
        $plan = ['name' => $target['plan'], 'around_the_clock' => $target['around_the_clock'],
            'answers' => array_map(fn (int $m): string => ResponseTargets::describe($m, $target['around_the_clock']), $target['minutes'])];

        return new JsonResponse(['plan' => $plan, 'data' => array_values($list->map(fn (Ticket $t): array => Tickets::summary($t, $previews[$t->id] ?? null))->all()),
            'counts' => ['open' => (int) ($counts['open'] ?? 0), 'waiting_on_customer' => (int) ($counts['waiting_on_customer'] ?? 0), 'resolved' => (int) ($counts['resolved'] ?? 0)]]);
    }

    public function store(TicketRequest $request, Organization $organization): JsonResponse
    {
        $ticket = $this->tickets->open($organization, $this->member($request, $organization), $request->ticket(), $request->attachments());

        return new JsonResponse(['data' => Tickets::full($ticket)], 201);
    }

    public function show(Request $request, Organization $organization, string $ticket): JsonResponse
    {
        $this->member($request, $organization);

        return new JsonResponse(['data' => Tickets::full($this->find($organization, $ticket))]);
    }

    public function reply(ReplyRequest $request, Organization $organization, string $ticket): JsonResponse
    {
        $found = $this->find($organization, $ticket);
        $this->tickets->reply($found, $this->member($request, $organization), trim($request->string('body')->toString()), $request->attachments());

        return new JsonResponse(['data' => Tickets::full($found->refresh())], 201);
    }

    public function resolve(Request $request, Organization $organization, string $ticket): JsonResponse
    {
        $this->member($request, $organization);

        return new JsonResponse(['data' => Tickets::full($this->tickets->resolve($this->find($organization, $ticket)))]);
    }

    /** A file on one of the organization's tickets (never one on a staff note). */
    public function attachment(Request $request, Organization $organization, string $attachment): StreamedResponse
    {
        $this->member($request, $organization);
        $file = Attachment::query()->with('message.ticket')->find($attachment);
        if ($file === null || $file->message->internal || $file->message->ticket->organization_id !== $organization->id) {
            throw new NotFoundHttpException;
        }

        return Storage::disk(Tickets::DISK)->download($file->path, $file->name, ['Content-Type' => $file->mime, 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Any ticket's file, for staff signed in to the admin panel (route middleware auth:staff). */
    public function staffAttachment(string $attachment): StreamedResponse
    {
        $file = Attachment::query()->find($attachment) ?? throw new NotFoundHttpException;

        return Storage::disk(Tickets::DISK)->download($file->path, $file->name, ['Content-Type' => $file->mime, 'X-Content-Type-Options' => 'nosniff']);
    }

    private function find(Organization $organization, string $id): Ticket
    {
        return Ticket::query()->where('organization_id', $organization->id)->find($id) ?? throw new NotFoundHttpException;
    }

    private function member(Request $request, Organization $organization): User
    {
        Membership::of($request, $organization);
        $user = $request->user();

        return $user instanceof User ? $user : throw new AccessDeniedHttpException;
    }
}
