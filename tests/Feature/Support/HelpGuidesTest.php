<?php

declare(strict_types=1);

use App\Filament\Resources\Support\Pages\ListHelpArticles;
use App\Models\Staff;
use App\Models\User;
use Livewire\Livewire;
use Modules\Support\Domain\HelpArticle;
use Modules\Support\Domain\HelpTopic;

/* Help guides (docs/SUPPORT.md §4). */

beforeEach(function (): void {
    $this->actingAs(User::factory()->create());
    $this->machines = HelpTopic::query()->where('slug', 'virtual-machines')->sole();
    $this->billing = HelpTopic::query()->where('slug', 'billing')->sole();
    $guide = fn (HelpTopic $topic, string $slug, string $title, string $body, bool $published = true) => HelpArticle::query()->create(['topic_id' => $topic->id, 'slug' => $slug,
        'title' => $title, 'summary' => "About {$title}", 'body' => $body, 'is_published' => $published]);
    $guide($this->machines, 'reset-a-password', 'Reset a machine password', 'Stop the machine, then choose **Reset password**.');
    $guide($this->machines, 'unreachable-after-reboot', 'A machine is unreachable after a reboot', 'Check the firewall and that nginx started: `systemctl status nginx`.');
    $guide($this->billing, 'how-prepaid-works', 'How prepaid billing works', 'Your wallet is charged hourly.');
    $guide($this->billing, 'draft-guide', 'A draft about passwords', 'Not ready.', false);
});

it('lists topics with published guides, searches them and suggests them for a ticket category', function (): void {
    $topics = collect($this->getJson('/api/v1/help/topics')->assertOk()->json('data'));
    expect($topics->pluck('count', 'slug')->all())->toBe(['virtual-machines' => 2, 'billing' => 1, 'kubernetes' => 1]);   // empty topics left out, drafts not counted

    // Every word must match somewhere; a title match comes first; drafts never show.
    expect(collect($this->getJson('/api/v1/help/articles?q=password')->assertOk()->json('data'))->pluck('slug')->all())->toBe(['reset-a-password'])
        ->and(collect($this->getJson('/api/v1/help/articles?q=nginx reboot')->json('data'))->pluck('slug')->all())->toBe(['unreachable-after-reboot'])
        ->and($this->getJson('/api/v1/help/articles?q=nothing-like-this')->json('data'))->toBe([])
        ->and(collect($this->getJson('/api/v1/help/articles?category=billing')->json('data'))->pluck('slug')->all())->toBe(['how-prepaid-works'])
        ->and(collect($this->getJson('/api/v1/help/articles?topic=virtual-machines')->json('data'))->pluck('slug')->sort()->values()->all())->toBe(['reset-a-password', 'unreachable-after-reboot']);

    $this->getJson('/api/v1/help/articles/draft-guide')->assertNotFound();
    $guide = $this->getJson('/api/v1/help/articles/reset-a-password')->assertOk()->json('data');
    expect($guide['html'])->toContain('<strong>Reset password</strong>')->and($guide['ticket_category'])->toBe('machines')
        ->and(collect($guide['related'])->pluck('slug')->all())->toBe(['unreachable-after-reboot']);
});

it('never shows HTML or unsafe links from a guide', function (): void {
    HelpArticle::query()->create(['topic_id' => $this->machines->id, 'slug' => 'tricky', 'title' => 'Tricky', 'summary' => 'x', 'is_published' => true,
        'body' => "Hello <script>alert(1)</script> <img src=x onerror=alert(1)>\n\n[click](javascript:alert(1)) and [docs](https://example.com)"]);
    $html = $this->getJson('/api/v1/help/articles/tricky')->assertOk()->json('data.html');
    expect($html)->not->toContain('<script')->not->toContain('onerror')->not->toContain('javascript:')->toContain('href="https://example.com"');
});

it('lets staff write a guide in admin', function (): void {
    $this->actingAs(Staff::query()->create(['name' => 'Ops', 'email' => 'ops@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    Livewire::test(ListHelpArticles::class)
        ->callAction('create', data: ['title' => 'Open a port', 'slug' => 'open-a-port', 'topic_id' => $this->machines->id, 'summary' => 'Allow traffic to a machine.', 'body' => 'Add a firewall rule.', 'is_published' => true])
        ->assertHasNoActionErrors();
    $this->getJson('/api/v1/help/articles/open-a-port')->assertOk()->assertJsonPath('data.title', 'Open a port');
});
