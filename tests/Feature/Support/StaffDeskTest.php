<?php

declare(strict_types=1);

use App\Filament\Resources\Support\Pages\ListTickets;
use App\Filament\Resources\Support\Pages\ViewTicket;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Support\Application\StaffDesk;
use Modules\Support\Domain\Attachment;
use Modules\Support\Domain\SavedReply;
use Modules\Support\Domain\Ticket;

/* The staff side of support (docs/SUPPORT.md §2): the queue, replies, internal notes, assignment, status. */

beforeEach(function (): void {
    Storage::fake('local');
    $this->owner = User::factory()->create(['name' => 'Priya Shah'])->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex'])->json('data.id');
    $this->base = "/api/v1/organizations/{$this->org}/support";
    $this->ticket = $this->postJson("{$this->base}/tickets", ['subject' => 'Website down after reboot', 'category' => 'machines', 'priority' => 'high',
        'body' => 'The site times out since the reboot.'])->assertCreated()->json('data.id');
    $this->staff = Staff::query()->create(['name' => 'Asha', 'email' => 'asha@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    $this->other = Staff::query()->create(['name' => 'Ravi', 'email' => 'ravi@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
});

it('lists tickets waiting for us first, and answers one: the customer sees the reply, never the note', function (): void {
    $this->actingAs($this->staff, 'staff');
    $ticket = Ticket::query()->findOrFail($this->ticket);
    Livewire::test(ListTickets::class)->assertCanSeeTableRecords([$ticket]);

    $saved = SavedReply::query()->create(['title' => 'Ask for nginx status', 'body' => "Hi {{name}},\nplease run systemctl status nginx."]);
    Livewire::test(ViewTicket::class, ['record' => $this->ticket])
        ->callAction('note', data: ['body' => 'Probably the nginx config after the kernel update.'])->assertHasNoActionErrors()
        ->mountAction('reply')->setActionData(['saved' => $saved->id])->assertActionDataSet(['body' => "Hi Priya,\nplease run systemctl status nginx."])
        ->callMountedAction()->assertHasNoActionErrors();

    $ticket->refresh();
    expect($ticket->status)->toBe('waiting_on_customer')->and($ticket->last_message_by)->toBe('staff')->and($ticket->assigned_to)->toBe($this->staff->id);
    // Waiting on the customer: off the "our turn" list.
    Livewire::test(ListTickets::class)->assertCanNotSeeTableRecords([$ticket]);

    $this->actingAs($this->owner);
    $messages = $this->getJson("{$this->base}/tickets/{$this->ticket}")->assertOk()->json('data.messages');
    expect(collect($messages)->pluck('body')->all())->toBe(['The site times out since the reboot.', "Hi Priya,\nplease run systemctl status nginx."])
        ->and($messages[1]['from'])->toBe('staff')->and($messages[1]['author'])->toBe('Asha');

    // The customer answers: our turn again.
    $this->postJson("{$this->base}/tickets/{$this->ticket}/replies", ['body' => 'nginx is failed: port 80 in use.'])->assertCreated();
    expect($ticket->fresh()->status)->toBe('open');
});

it('assigns, changes status and priority, and serves files to staff only behind the panel sign-in', function (): void {
    $this->actingAs($this->staff, 'staff');
    Livewire::test(ViewTicket::class, ['record' => $this->ticket])
        ->callAction('assign', data: ['assigned_to' => $this->other->id])->assertHasNoActionErrors()
        ->callAction('update', data: ['status' => 'resolved', 'priority' => 'urgent'])->assertHasNoActionErrors();
    $ticket = Ticket::query()->findOrFail($this->ticket);
    expect($ticket->assigned_to)->toBe($this->other->id)->and($ticket->status)->toBe('resolved')->and($ticket->priority)->toBe('urgent')->and($ticket->resolved_at)->not->toBeNull();

    // A file stored for this ticket is recorded with the note; a path outside its folder is ignored.
    Storage::disk('local')->put("support/{$this->ticket}/trace.txt", 'stack trace');
    app(StaffDesk::class)->note($ticket, $this->staff, 'Trace from the logs.', ["support/{$this->ticket}/trace.txt" => 'trace.txt', 'support/other/x.txt' => 'x.txt']);
    $file = Attachment::query()->sole();
    expect($file->name)->toBe('trace.txt');
    $this->get("/admin/support-files/{$file->id}")->assertOk();
    // Not for customers (the API hides staff notes' files) nor anyone signed out of the panel.
    $this->app['auth']->forgetGuards();
    $this->flushSession();
    $this->get("/admin/support-files/{$file->id}")->assertRedirect();
});
