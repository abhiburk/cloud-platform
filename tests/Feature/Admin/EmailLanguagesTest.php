<?php

declare(strict_types=1);

use App\Filament\Resources\Team\EmailTemplateResource;
use App\Filament\Resources\Team\Pages\ListEmailTemplates;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Modules\Notifications\Application\EmailCatalog;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Domain\EmailTemplate;
use Modules\Notifications\Domain\EmailTemplateTranslation;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Application\OrganizationService;
use Modules\Site\Application\Settings;

/* Emails in more languages (docs/PORTAL_IMPROVEMENTS.md §3). */

it('sends an email in the person\'s language when it is translated, in English otherwise', function (): void {
    EmailCatalog::sync();
    app(Settings::class)->set(['email.languages' => ['hi']], null);
    $this->getJson('/api/v1/site')->assertJsonPath('data.languages', [['code' => 'en', 'name' => 'English'], ['code' => 'hi', 'name' => 'Hindi']]);

    $asha = User::factory()->create(['name' => 'Asha'])->fresh();
    $org = app(OrganizationService::class)->create($asha, 'Globex');
    $this->actingAs($asha)->patchJson('/api/v1/me', ['locale' => 'hi'])->assertOk()->assertJsonPath('data.locale', 'hi');
    $this->actingAs($asha)->patchJson('/api/v1/me', ['locale' => 'fr'])->assertUnprocessable();   // not offered

    // Staff translate one email in the editor (Language: Hindi).
    $this->actingAs(Staff::query()->create(['name' => 'Ravi', 'email' => 'ravi-lang@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    $ready = EmailTemplate::query()->findOrFail('machine.ready');
    Livewire::test(ListEmailTemplates::class)->callTableAction('edit', $ready, data: ['language' => 'hi', 'subject' => 'आपकी मशीन {{machine}} तैयार है',
        'body' => '<p>नमस्ते <span data-type="mergeTag" data-id="name"></span>, <span data-type="mergeTag" data-id="machine"></span> चल रही है।</p>'])->assertHasNoTableActionErrors();
    expect(EmailTemplateTranslation::query()->where('key', 'machine.ready')->where('locale', 'hi')->exists())->toBeTrue()
        ->and($ready->refresh()->subject)->toBeNull();   // English untouched

    Notification::fake();
    $send = fn (string $template) => Notification::send($asha->fresh(), tap(new PortalMessage(Category::Resources, 'x', 'y', '/', 'info', $org->id, template: $template, vars: ['machine' => 'web-01']),
        fn (PortalMessage $m) => $m->channels = ['mail']));
    $send('machine.ready');
    $send('machine.resized');
    $sent = Notification::sent($asha, PortalMessage::class);
    expect(app()->getLocale())->toBe('en');
    app()->setLocale('hi');   // Laravel renders a notification in its notifiable's locale
    expect($sent->first()->toMail($asha)->subject)->toBe('आपकी मशीन web-01 तैयार है')
        ->and((string) $sent->first()->toMail($asha)->render())->toContain('नमस्ते Asha')
        ->and($sent->last()->toMail($asha)->subject)->toBe('web-01 is now');   // no Hindi translation: English (no size given here)
    app()->setLocale('en');
    expect($asha->fresh()->preferredLocale())->toBe('hi');

    // The English text unchanged in a language: no translation (that language gets English).
    $english = EmailTemplateResource::fill($ready->refresh());
    // Language first (choosing it loads its translation), then the English text pasted back.
    Livewire::test(ListEmailTemplates::class)->callTableAction('edit', $ready, data: ['language' => 'hi', 'subject' => $english['subject'], 'body' => $english['body']]);
    expect(EmailTemplateTranslation::query()->where('locale', 'hi')->exists())->toBeFalse();
});
