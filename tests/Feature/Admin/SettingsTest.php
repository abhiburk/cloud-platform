<?php

declare(strict_types=1);

use App\Filament\Pages\Settings as SettingsPage;
use App\Models\AdminAuditLog;
use App\Models\Staff;
use App\Models\StaffRole;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Modules\Notifications\Application\MailSettings;
use Modules\Site\Application\Settings;
use Modules\Site\Application\SettingsRegistry;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;

/* Platform settings and email delivery (docs/PLATFORM_SETTINGS_PLAN.md §1, §3). */

function settingsAdmin(StaffRole $role = StaffRole::Admin): Staff
{
    $staff = Staff::query()->create(['name' => 'Asha', 'email' => "asha-{$role->value}@jeev.cloud", 'password' => 'a long staff password', 'is_active' => true, 'role' => $role]);
    test()->actingAs($staff, 'staff');
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    return $staff;
}

it('explains every setting in plain words', function (): void {
    foreach (SettingsRegistry::GROUPS as $group) {
        expect($group['title'])->not->toBe('')->and($group['intro'])->not->toBe('');
        foreach ($group['settings'] as $key => $setting) {
            expect([$key, $setting['title'] !== '', $setting['meaning'] !== '', $setting['use'] !== ''])->toBe([$key, true, true, true]);
        }
    }
});

it('shows the settings page to admins only', function (): void {
    settingsAdmin();
    $this->get('/admin/settings')->assertOk()->assertSee(['Settings', 'Email delivery', 'Use these settings', 'When to change it', 'changed from default']);
    $this->flushSession();
    settingsAdmin(StaffRole::Support);
    $this->get('/admin/settings')->assertForbidden();
});

it('saves changes, encrypts the password, keeps it when left empty, and audits without secrets', function (): void {
    $staff = settingsAdmin();
    Livewire::test(SettingsPage::class)->set('data.mail__host', 'smtp.example.com')->set('data.mail__password', 's3cret-pass')->set('data.mail__from_address', 'no-reply@example.com')
        ->call('save')->assertHasNoErrors();
    $settings = app(Settings::class);
    expect($settings->get('mail.host'))->toBe('smtp.example.com')->and($settings->get('mail.password'))->toBe('s3cret-pass')
        ->and((string) DB::table('platform_settings')->where('key', 'mail.password')->value('value'))->not->toContain('s3cret-pass')
        ->and($settings->changed())->toContain('mail.host');
    $log = AdminAuditLog::query()->where('subject_type', 'Settings')->sole();
    expect($log->staff_id)->toBe($staff->id)->and($log->changes['mail.password'])->toBe(['(hidden)', '(changed)'])->and($log->changes['mail.host'])->toBe(['', 'smtp.example.com']);

    // Empty password: the saved one stays. Back to the default: the row goes.
    Livewire::test(SettingsPage::class)->set('data.mail__password', '')->set('data.mail__host', '')->call('save')->assertHasNoErrors();
    expect($settings->get('mail.password'))->toBe('s3cret-pass')->and(DB::table('platform_settings')->where('key', 'mail.host')->exists())->toBeFalse();

    Livewire::test(SettingsPage::class)->set('data.mail__from_address', 'not an email')->call('save')->assertHasErrors(['data.mail__from_address']);
});

it('switches the mail server on only with details a test email went through', function (): void {
    settingsAdmin();
    $page = Livewire::test(SettingsPage::class)->set('data.mail__host', 'smtp.example.com')->set('data.mail__custom', true)->call('save')->assertHasErrors(['data.mail__custom']);
    expect(app(Settings::class)->get('mail.custom'))->toBeFalse();

    // A test went through with exactly these details (the real send needs a server): now it can be switched on.
    $s = ['host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'tls', 'username' => '', 'password' => '', 'from_address' => ''];
    app(Settings::class)->remember('internal.mail.tested', MailSettings::fingerprint($s));
    $page->call('save')->assertHasNoErrors();
    expect(app(Settings::class)->get('mail.custom'))->toBeTrue();
});

it('sends through .env until switched on, then through the saved server, alerting admins when it fails', function (): void {
    $admin = settingsAdmin();
    Mail::raw('Hello', fn ($m) => $m->to('a@example.com')->subject('Via env'));
    expect(Mail::mailer('array')->getSymfonyTransport()->messages())->toHaveCount(1);   // the .env mailer (array in tests)

    app(Settings::class)->set(['mail.host' => '127.0.0.1', 'mail.port' => 1, 'mail.encryption' => 'none', 'mail.from_address' => 'billing@acme.test', 'mail.reply_to' => 'help@acme.test'], null);
    app(Settings::class)->set(['mail.custom' => true], null);
    expect(fn () => Mail::raw('Hello', fn ($m) => $m->to('a@example.com')->subject('Via settings')))->toThrow(TransportException::class);
    expect(Mail::mailer('array')->getSymfonyTransport()->messages())->toHaveCount(1)   // not through .env
        ->and($admin->notifications()->count())->toBe(1);

    // From and reply-to follow the settings (an email's own from stays).
    $email = (new Email)->from((string) config('mail.from.address'));
    app(MailSettings::class)->address($email);
    expect($email->getFrom()[0]->getAddress())->toBe('billing@acme.test')->and($email->getReplyTo()[0]->getAddress())->toBe('help@acme.test');
    $own = (new Email)->from('ceo@acme.test');
    app(MailSettings::class)->address($own);
    expect($own->getFrom()[0]->getAddress())->toBe('ceo@acme.test');
});

it('edits blocked domains as a cleaned list and shows only the chosen captcha provider\'s keys', function (): void {
    settingsAdmin();
    $page = Livewire::test(SettingsPage::class)->assertSee(['Blocked email domains', 'mailinator.com', 'Countries served', 'Provider in use'])
        ->assertDontSee('Cloudflare Turnstile site key');
    $page->set('data.signup__blocked_domains', ['Spam.Example', '@junk.test', 'not a domain', 'spam.example'])->set('data.captcha__provider', 'turnstile')
        ->assertSee('Cloudflare Turnstile site key')->assertDontSee('hCaptcha site key')
        ->set('data.captcha__turnstile__site_key', '0x4AAA')->set('data.captcha__turnstile__secret', 'sec')->call('save')->assertHasNoErrors();
    expect(app(Settings::class)->get('signup.blocked_domains'))->toBe(['spam.example', 'junk.test'])
        ->and(app(Settings::class)->get('captcha.turnstile.secret'))->toBe('sec');
});
