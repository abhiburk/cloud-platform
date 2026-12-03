<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Organizations\Domain\Member;
use Modules\Support\Domain\Attachment;
use Modules\Support\Domain\Message;
use Modules\Support\Domain\Ticket;

/* Support tickets from the customer's side (docs/SUPPORT.md). */

beforeEach(function (): void {
    Storage::fake('local');
    $this->owner = User::factory()->create()->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex'])->json('data.id');
    $this->base = "/api/v1/organizations/{$this->org}/support";
});

function ticketBody(array $overrides = []): array
{
    return ['subject' => 'Website down after reboot', 'category' => 'machines', 'priority' => 'high', 'body' => 'The site times out since the reboot; SSH works.', ...$overrides];
}

it('opens a ticket with files, lists it, and keeps its files private to the organization', function (): void {
    $created = $this->post("{$this->base}/tickets", [...ticketBody(['reference' => 'INV/26-27/00007']), 'files' => [UploadedFile::fake()->image('timeout.png')]],
        ['Accept' => 'application/json'])->assertCreated()->json('data');
    expect($created)->toMatchArray(['subject' => 'Website down after reboot', 'status' => 'open', 'priority' => 'high', 'category' => 'machines',
        'about' => ['type' => 'reference', 'id' => null, 'label' => 'INV/26-27/00007']])
        ->and($created['number'])->toStartWith('T-')->and($created['messages'])->toHaveCount(1)
        ->and($created['messages'][0]['attachments'][0]['name'])->toBe('timeout.png');

    $list = $this->getJson("{$this->base}/tickets")->assertOk()->json();
    expect($list['data'][0]['preview'])->toBe('You: The site times out since the reboot; SSH works.')->and($list['counts'])->toBe(['open' => 1, 'waiting_on_customer' => 0, 'resolved' => 0]);
    $this->getJson("{$this->base}/tickets?q=".substr($created['number'], 2))->assertOk()->assertJsonCount(1, 'data');
    $this->getJson("{$this->base}/tickets?q=nothing-like-this")->assertOk()->assertJsonCount(0, 'data');

    $file = $created['messages'][0]['attachments'][0]['id'];
    $this->get("{$this->base}/attachments/{$file}")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

    // Another organization sees neither the ticket nor its files.
    $stranger = User::factory()->create();
    $other = $this->actingAs($stranger)->postJson('/api/v1/organizations', ['name' => 'Initech'])->json('data.id');
    $this->getJson("/api/v1/organizations/{$other}/support/tickets/{$created['id']}")->assertNotFound();
    $this->get("/api/v1/organizations/{$other}/support/attachments/{$file}")->assertNotFound();
    $this->getJson("{$this->base}/tickets")->assertNotFound();   // not even that the organization exists
});

it('reopens a ticket on a reply, resolves it, and hides staff notes and their files', function (): void {
    $id = $this->postJson("{$this->base}/tickets", ticketBody())->assertCreated()->json('data.id');
    $ticket = Ticket::query()->findOrFail($id);
    // Staff answered (piece 2 writes these): their turn is over, and a note stays internal.
    $staff = Message::query()->create(['ticket_id' => $id, 'author_type' => 'staff', 'author_name' => 'Asha', 'body' => 'Please run systemctl status nginx.', 'internal' => false, 'created_at' => now()]);
    $note = Message::query()->create(['ticket_id' => $id, 'author_type' => 'staff', 'author_name' => 'Asha', 'body' => 'Probably nginx config.', 'internal' => true, 'created_at' => now()]);
    $ticket->forceFill(['status' => 'waiting_on_customer', 'last_message_by' => 'staff'])->save();
    $hidden = Attachment::query()->create(['message_id' => $note->id, 'path' => 'support/x.txt', 'name' => 'x.txt', 'mime' => 'text/plain', 'size' => 1, 'created_at' => now()]);

    $shown = $this->getJson("{$this->base}/tickets/{$id}")->assertOk()->json('data');
    expect(collect($shown['messages'])->pluck('body')->all())->toBe(['The site times out since the reboot; SSH works.', 'Please run systemctl status nginx.'])
        ->and($shown['status'])->toBe('waiting_on_customer');
    $this->get("{$this->base}/attachments/{$hidden->id}")->assertNotFound();

    $this->postJson("{$this->base}/tickets/{$id}/resolve")->assertOk()->assertJsonPath('data.status', 'resolved');
    $this->postJson("{$this->base}/tickets/{$id}/replies", ['body' => 'It broke again.'])->assertCreated()->assertJsonPath('data.status', 'open')
        ->assertJsonPath('data.last_message_by', 'customer');
    expect($staff->fresh())->not->toBeNull();
});

it('checks what a ticket is about, its fields and its files', function (): void {
    $this->postJson("{$this->base}/tickets", ticketBody(['machine_id' => '01a23101-7ceb-7b3f-8666-8c6db7ae2ecf']))->assertUnprocessable()->assertJsonValidationErrors('machine_id');
    $this->postJson("{$this->base}/tickets", ticketBody(['category' => 'nope', 'priority' => 'asap', 'body' => 'short']))->assertUnprocessable()
        ->assertJsonValidationErrors(['category', 'priority', 'body']);
    $this->post("{$this->base}/tickets", [...ticketBody(), 'files' => [UploadedFile::fake()->create('tool.exe', 10, 'application/x-msdownload')]], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('files.0');

    // Any member can ask, not only owners.
    $member = User::factory()->create();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'billing']);
    $this->actingAs($member)->postJson("{$this->base}/tickets", ticketBody(['category' => 'billing']))->assertCreated();
});
