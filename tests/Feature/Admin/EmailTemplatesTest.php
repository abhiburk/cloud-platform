<?php

declare(strict_types=1);

use App\Filament\Resources\Team\EmailTemplateResource;
use App\Filament\Resources\Team\Pages\ListEmailTemplates;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Mail\Markdown;
use Livewire\Livewire;
use Modules\Billing\Application\BillingAlerts;
use Modules\Notifications\Application\EmailCatalog;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Domain\EmailTemplate;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Application\OrganizationService;

/* Email templates (docs/ADMIN_PLAN.md §7.6): staff's own wording of a customer email, by its key. */

it('sends every email from its template: the default text, or staff\'s wording, with its variables as plain text', function (): void {
    EmailCatalog::sync();
    $user = User::factory()->create(['name' => 'Asha'])->fresh();
    $org = app(OrganizationService::class)->create($user, 'Globex');
    $message = new PortalMessage(Category::Resources, 'web-01 is ready', 'It answers at 203.0.113.10.', '/virtual-machines/1', 'success', $org->id,
        template: 'machine.ready', vars: ['machine' => 'web-01', 'ip' => '203.0.113.10']);
    $mail = $message->toMail($user);
    expect($mail->subject)->toBe('Your machine web-01 is ready')
        ->and($mail->introLines[0])->toBe('Hello Asha,')->and($mail->introLines[1])->toBe('Your new machine web-01 is up and running. It answers at 203.0.113.10.');

    EmailTemplate::query()->whereKey('machine.ready')->update(['subject' => '{{machine}} is up, {{name}}', 'body' => "Hi {{name}} from {{organization}},\n\n{{machine}} answers at {{ip}}. <b>{{unknown}}</b>"]);
    $mail = $message->toMail($user);
    expect($mail->subject)->toBe('web-01 is up, Asha')->and($mail->introLines)->toBe(['Hi Asha from Globex,', 'web-01 answers at 203.0.113.10. <b></b>'])
        ->and((string) $mail->render())->toContain('&lt;b&gt;');   // staff's text is escaped like any line

    // An email without a key keeps its built-in text.
    expect((new PortalMessage(Category::Resources, 'Plain', 'Just this.'))->toMail($user)->introLines[0])->toBe('Just this.');
});

it('has a template for every CloudBill event the portal emails about', function (): void {
    foreach (BillingAlerts::EVENTS as $event) {
        expect(EmailCatalog::all())->toHaveKey(EmailCatalog::billingKey($event));
    }
});

it('lists every email in a searchable, filterable table, edits, previews and resets one', function (): void {
    EmailCatalog::sync();
    $this->actingAs(Staff::query()->create(['name' => 'Asha', 'email' => 'asha-mail@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    $ready = EmailTemplate::query()->findOrFail('machine.ready');
    Livewire::test(ListEmailTemplates::class)->assertCanSeeTableRecords([$ready])->assertSee('Machine ready')->assertSee('Wallet running low')
        ->searchTable('VPC ready')->assertCanSeeTableRecords([EmailTemplate::query()->findOrFail('vpc.ready')])->assertCanNotSeeTableRecords([$ready])
        ->searchTable('')->filterTable('is_live', false)->assertCanSeeTableRecords([EmailTemplate::query()->findOrFail('backup.completed')])->assertCanNotSeeTableRecords([$ready])
        ->removeTableFilters()
        ->callTableAction('edit', $ready, data: ['subject' => 'Ready: {{machine}}', 'body' => "{{machine}} is up.\n\n{{body}}"])->assertHasNoTableActionErrors()
        ->filterTable('customised', true)->assertCanSeeTableRecords([$ready->refresh()]);
    expect((string) EmailTemplateResource::preview($ready->refresh()))->toContain('Ready: web-01')->toContain('web-01 is up.');

    Livewire::test(ListEmailTemplates::class)->callTableAction('reset', $ready);
    expect($ready->refresh()->subject)->toBe(EmailCatalog::all()['machine.ready']['subject']);
});

it('renders email markdown even with Livewire\'s morph markers compiled into the views', function (): void {
    view()->addNamespace('test-mail', base_path('tests/fixtures/mail'));
    $html = (string) app(Markdown::class)->render('test-mail::markers');
    expect($html)->toContain('<h1')->toContain('Hello!')->not->toContain('# Hello!');
});
