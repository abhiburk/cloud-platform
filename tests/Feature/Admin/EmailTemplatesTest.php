<?php

declare(strict_types=1);

use App\Filament\Resources\Team\EmailTemplateResource;
use App\Filament\Resources\Team\Pages\ListEmailTemplates;
use App\Filament\Resources\Team\Pages\ViewEmailTemplate;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Modules\Billing\Application\BillingAlerts;
use Modules\Notifications\Application\EmailCatalog;
use Modules\Notifications\Application\EmailTemplates;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Domain\EmailTemplate;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Notifications\Messages\TemplatedEmail;
use Modules\Organizations\Application\OrganizationService;

/* Email templates (docs/PLATFORM_SETTINGS_PLAN.md §2): every email from its template, in the branded layout. */

it('sends every email from its template: the default text, or staff\'s wording, with its variables as text', function (): void {
    EmailCatalog::sync();
    $user = User::factory()->create(['name' => 'Asha'])->fresh();
    $org = app(OrganizationService::class)->create($user, 'Globex');
    $message = new PortalMessage(Category::Resources, 'web-01 is ready', 'It answers at 203.0.113.10.', '/virtual-machines/1', 'success', $org->id,
        template: 'machine.ready', vars: ['machine' => 'web-01', 'ip' => '203.0.113.10']);
    $mail = $message->toMail($user);
    $html = (string) $mail->render();
    expect($mail->subject)->toBe('Your machine web-01 is ready')->and($mail->actionUrl)->toEndWith('/virtual-machines/1')
        ->and($html)->toContain('Hello Asha,')->toContain('<strong>web-01</strong>')->toContain('Public IP: 203.0.113.10')->toContain('The Jeev Cloud team')
        ->toContain('Account settings → Notifications');   // the footer says why, and where to choose

    // Staff's wording (rich text), and wording saved as plain text before the rich editor: both work.
    EmailTemplate::query()->whereKey('machine.ready')->update(['subject' => '{{machine}} is up, {{name}}',
        'body' => '<p>Hi <span data-type="mergeTag" data-id="name"></span> from <span data-type="mergeTag" data-id="organization"></span>, <span data-type="mergeTag" data-id="machine"></span> answers.</p><script>alert(1)</script>']);
    $mail = $message->toMail($user);
    expect($mail->subject)->toBe('web-01 is up, Asha')->and((string) $mail->render())->toContain('Hi Asha from Globex, web-01 answers.')->not->toContain('<script>');
    EmailTemplate::query()->whereKey('machine.ready')->update(['subject' => null, 'body' => "Old {{machine}} text.\n\nSecond paragraph."]);
    expect((string) $message->toMail($user)->render())->toContain('<p>Old web-01 text.</p>')->toContain('<p>Second paragraph.</p>');

    // A variable is text, never markup.
    $evil = new PortalMessage(Category::Resources, 'x', 'y', null, 'info', $org->id, template: 'machine.ready', vars: ['machine' => '<img src=x onerror=alert(1)>']);
    expect((string) $evil->toMail($user)->render())->not->toContain('<img src=x')->toContain('&lt;img');
});

it('names a template the catalog has for every email the portal sends', function (): void {
    $keys = array_keys(EmailCatalog::all());
    $used = [];
    foreach (['app', 'modules'] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($dir))) as $file) {
            if ($file->getExtension() === 'php' && preg_match_all("/(?:template: |EmailTemplates::mail\\(|new TemplatedEmail\\()'([a-z_]+\\.[a-z_]+)'/", (string) file_get_contents($file->getPathname()), $m)) {
                $used = [...$used, ...$m[1]];
            }
        }
    }
    expect(array_values(array_diff(array_unique($used), $keys)))->toBe([])->and(count(array_unique($used)))->toBeGreaterThanOrEqual(30);
    // No email is built by hand any more: every MailMessage comes from a template.
    foreach (['app', 'modules'] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($dir))) as $file) {
            if ($file->getExtension() === 'php' && ! str_ends_with($file->getPathname(), 'EmailTemplates.php')) {
                expect([$file->getFilename(), str_contains((string) file_get_contents($file->getPathname()), 'new MailMessage')])->toBe([$file->getFilename(), false]);
            }
        }
    }
});

it('welcomes a new customer once, when their email is first confirmed', function (): void {
    Notification::fake();
    $user = User::factory()->unverified()->create(['name' => 'Asha']);
    event(new Verified($user));
    event(new Verified($user));   // a later confirmation (a changed email): no second welcome
    Notification::assertSentToTimes($user, TemplatedEmail::class, 1);
    expect(EmailTemplates::render('account.welcome', ['name' => 'Asha'])['subject'])->toBe('Welcome to Jeev Cloud, Asha');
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
        ->searchTable('')->filterTable('is_live', false)->assertCanNotSeeTableRecords([$ready, EmailTemplate::query()->findOrFail('kubernetes.ready')])   // every email is sent now
        ->removeTableFilters()
        ->callTableAction('edit', $ready, data: ['subject' => 'Ready: {{machine}}', 'body' => '<p><span data-type="mergeTag" data-id="machine"></span> is up.</p>'])->assertHasNoTableActionErrors()
        ->filterTable('customised', true)->assertCanSeeTableRecords([$ready->refresh()]);
    expect((string) EmailTemplateResource::preview($ready->refresh()))->toContain('Ready: web-01')->toContain('web-01 is up.');

    // Saving the default wording unchanged stores nothing (so improved defaults still apply).
    $vpc = EmailTemplate::query()->findOrFail('vpc.ready');
    Livewire::test(ListEmailTemplates::class)->callTableAction('edit', $vpc, data: EmailTemplateResource::fill($vpc))->assertHasNoTableActionErrors();
    expect($vpc->refresh()->only(['subject', 'body']))->toBe(['subject' => null, 'body' => null]);

    Livewire::test(ListEmailTemplates::class)->callTableAction('test', $ready)->callTableAction('reset', $ready);
    expect($ready->refresh()->only(['subject', 'body']))->toBe(['subject' => null, 'body' => null]);
});

it('renders email markdown even with Livewire\'s morph markers compiled into the views', function (): void {
    view()->addNamespace('test-mail', base_path('tests/fixtures/mail'));
    $html = (string) app(Markdown::class)->render('test-mail::markers');
    expect($html)->toContain('<h1')->toContain('Hello!')->not->toContain('# Hello!');
});

it('opens an email\'s page like CloudBill\'s notification templates: edit first, the rest under the three dots', function (): void {
    EmailCatalog::sync();
    $this->actingAs(Staff::query()->create(['name' => 'Asha', 'email' => 'asha-page@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    $ready = EmailTemplate::query()->findOrFail('machine.ready');
    $this->get(EmailTemplateResource::getUrl('view', ['record' => $ready]))->assertOk()
        ->assertSee(['Machine ready', 'Your machine web-01 is ready', 'When it is sent', 'A new machine is running.', 'Text (with sample values)']);
    Livewire::test(ViewEmailTemplate::class, ['record' => $ready->key])
        ->assertActionVisible('edit')->assertActionExists('preview')->assertActionExists('reset');
    expect(view('filament.components.template-variables', ['groups' => EmailTemplateResource::variableGroups($ready)])->render())
        ->toContain('Variables you can use')->toContain('This email')->toContain('Every email')->toContain('Machine name');
    expect(collect(EmailTemplateResource::variableGroups($ready)[0]['variables'])->keys()->all())->toBe(['machine', 'ip']);
});
