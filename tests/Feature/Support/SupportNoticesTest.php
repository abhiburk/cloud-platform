<?php

declare(strict_types=1);

use App\Models\Staff;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Support\Application\StaffDesk;
use Modules\Support\Domain\Ticket;
use Modules\Support\Notifications\StaffTicketNotice;

/* Support notifications (docs/SUPPORT.md §5): customers hear of replies and resolutions, staff of new tickets,
   replies and targets about to be missed. */

beforeEach(function (): void {
    $this->owner = User::factory()->create(['name' => 'Priya Shah'])->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex'])->json('data.id');
    $this->base = "/api/v1/organizations/{$this->org}/support";
    $this->asha = Staff::query()->create(['name' => 'Asha', 'email' => 'asha@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    $this->ravi = Staff::query()->create(['name' => 'Ravi', 'email' => 'ravi@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    Staff::query()->create(['name' => 'Gone', 'email' => 'gone@jeev.cloud', 'password' => 'a long staff password', 'is_active' => false]);
});

it('tells staff of a new ticket and the customer of our reply and of resolving it', function (): void {
    Notification::fake();
    $id = $this->postJson("{$this->base}/tickets", ['subject' => 'Website down', 'category' => 'machines', 'priority' => 'high', 'body' => 'The site times out since the reboot.'])->json('data.id');
    // Nobody has it yet: every active staff member hears (never an inactive one).
    Notification::assertSentTo([$this->asha, $this->ravi], StaffTicketNotice::class, fn (StaffTicketNotice $n) => str_starts_with($n->subject, 'New ticket T-') && str_contains($n->subject, '(High): Website down')
        && $n->quote === 'The site times out since the reboot.' && str_ends_with($n->url, "/admin/support/tickets/{$id}"));
    Notification::assertSentToTimes($this->asha, StaffTicketNotice::class, 1);

    $ticket = Ticket::query()->findOrFail($id);
    app(StaffDesk::class)->reply($ticket, $this->asha, "Please run\nsystemctl status nginx.");
    Notification::assertSentTo($this->owner, PortalMessage::class, fn (PortalMessage $m) => $m->title === "{$ticket->reference()}: Asha replied"
        && $m->body === 'Please run systemctl status nginx.' && $m->link === "/support/{$id}" && $m->category === Category::Support);

    // The customer answers: only the assignee (Asha, who answered) hears.
    Notification::fake();
    $this->postJson("{$this->base}/tickets/{$id}/replies", ['body' => 'nginx failed: port 80 in use.'])->assertCreated();
    Notification::assertSentTo($this->asha, StaffTicketNotice::class, fn (StaffTicketNotice $n) => str_ends_with($n->subject, 'the customer replied'));
    Notification::assertNotSentTo($this->ravi, StaffTicketNotice::class);

    app(StaffDesk::class)->update($ticket->refresh(), ['status' => 'resolved']);
    Notification::assertSentTo($this->owner, PortalMessage::class, fn (PortalMessage $m) => $m->title === "{$ticket->reference()} is resolved");
});

it('tells the assignee once when an answer is due soon and once when it is overdue', function (): void {
    Notification::fake();
    $id = $this->postJson("{$this->base}/tickets", ['subject' => 'Site down', 'category' => 'machines', 'priority' => 'urgent', 'body' => 'Everything returns 502.'])->json('data.id');
    $ticket = Ticket::query()->findOrFail($id);
    $ticket->forceFill(['assigned_to' => $this->ravi->id, 'respond_by' => now()->addMinutes(20)])->save();
    Notification::fake();

    $this->artisan('platform:support:targets')->assertSuccessful();
    $this->artisan('platform:support:targets')->assertSuccessful();
    Notification::assertSentToTimes($this->ravi, StaffTicketNotice::class, 1);
    Notification::assertSentTo($this->ravi, StaffTicketNotice::class, fn (StaffTicketNotice $n) => str_ends_with($n->subject, 'is due soon'));

    $this->travel(30)->minutes();
    $this->artisan('platform:support:targets')->assertSuccessful();
    $this->artisan('platform:support:targets')->assertSuccessful();
    Notification::assertSentToTimes($this->ravi, StaffTicketNotice::class, 2);
    Notification::assertNotSentTo($this->asha, StaffTicketNotice::class);
});

it('shows staff replies formatted (Markdown, HTML removed) and emails their plain words', function (): void {
    Notification::fake();
    $id = $this->postJson("{$this->base}/tickets", ['subject' => 'Website down', 'category' => 'machines', 'priority' => 'high', 'body' => 'It times out **badly**.'])->json('data.id');
    $ticket = Ticket::query()->findOrFail($id);
    app(StaffDesk::class)->reply($ticket, $this->asha, "Please run:\n\n- `systemctl status nginx`\n- **then** reply here <script>alert(1)</script>");
    $messages = $this->getJson("{$this->base}/tickets/{$id}")->assertOk()->json('data.messages');
    expect($messages[0]['body_html'])->toBeNull()   // the customer's own words stay plain text
        ->and($messages[1]['body_html'])->toContain('<li><code>systemctl status nginx</code></li>')->toContain('<strong>then</strong>')->not->toContain('<script>');
    Notification::assertSentTo($this->owner, PortalMessage::class, fn (PortalMessage $m) => str_contains($m->body, 'systemctl status nginx') && ! str_contains($m->body, '**'));
});
