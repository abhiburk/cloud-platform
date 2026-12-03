<?php

declare(strict_types=1);

use App\Filament\Pages\EmailTemplatesPage;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Mail\Markdown;
use Livewire\Livewire;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Domain\EmailTemplate;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Application\OrganizationService;

/* Email templates (docs/ADMIN_PLAN.md §7.6): staff's own wording of a customer email, by its key. */

it('sends the built-in text until staff enable their own, filling its variables as plain text', function (): void {
    $user = User::factory()->create(['name' => 'Asha'])->fresh();
    $org = app(OrganizationService::class)->create($user, 'Globex');
    $message = new PortalMessage(Category::Resources, 'web-01 is ready', 'Your new machine is running at 203.0.113.10.', '/virtual-machines/1', 'success', $org->id,
        template: 'machine.ready', vars: ['machine' => 'web-01', 'ip' => '203.0.113.10']);
    expect($message->toMail($user)->subject)->toBe('web-01 is ready')->and($message->toMail($user)->introLines[0])->toBe('Your new machine is running at 203.0.113.10.');

    EmailTemplate::query()->create(['key' => 'machine.ready', 'subject' => '{{machine}} is up, {{name}}', 'body' => "Hi {{name}} from {{organization}},\n\n{{machine}} answers at {{ip}}. <b>{{unknown}}</b>\n\n{{body}}", 'is_enabled' => true]);
    $mail = $message->toMail($user);
    expect($mail->subject)->toBe('web-01 is up, Asha')
        ->and($mail->introLines)->toBe(['Hi Asha from Globex,', 'web-01 answers at 203.0.113.10. <b></b>', 'Your new machine is running at 203.0.113.10.'])
        ->and((string) $mail->render())->toContain('&lt;b&gt;');   // staff's text is escaped like any line

    EmailTemplate::query()->whereKey('machine.ready')->update(['is_enabled' => false]);
    expect($message->toMail($user)->subject)->toBe('web-01 is ready');
});

it('lists every customer email for admins, edits one and previews it as sent', function (): void {
    $this->actingAs(Staff::query()->create(['name' => 'Asha', 'email' => 'asha-mail@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    Livewire::test(EmailTemplatesPage::class)->assertSee('Machine ready')->assertSee('Billing: wallet balance low')->assertSee('Built-in')
        ->callTableAction('edit', 'machine.ready', data: ['subject' => 'Ready: {{machine}}', 'body' => "{{machine}} is up.\n\n{{body}}", 'is_enabled' => true])->assertHasNoTableActionErrors();
    expect(EmailTemplate::query()->findOrFail('machine.ready')->is_enabled)->toBeTrue();
    $page = Livewire::test(EmailTemplatesPage::class)->assertSee('Your own');
    $preview = (string) $page->instance()->previewHtml('machine.ready');
    expect($preview)->toContain('Ready: web-01')->toContain('web-01 is up.');
});

it('renders email markdown even with Livewire\'s morph markers compiled into the views', function (): void {
    view()->addNamespace('test-mail', base_path('tests/fixtures/mail'));
    $html = (string) app(Markdown::class)->render('test-mail::markers');
    expect($html)->toContain('<h1')->toContain('Hello!')->not->toContain('# Hello!');
});
