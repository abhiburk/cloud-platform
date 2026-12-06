<?php

declare(strict_types=1);

use App\Filament\Resources\NotificationChannels\Pages\ManageNotificationChannels;
use App\Filament\Resources\NotificationChannels\Pages\ViewNotificationChannel;
use App\Filament\Resources\Team\Pages\ListEmailTemplates;
use App\Models\Staff;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Modules\Notifications\Application\EmailCatalog;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Domain\ChannelDelivery;
use Modules\Notifications\Domain\ChannelTemplate;
use Modules\Notifications\Domain\EmailTemplate;
use Modules\Notifications\Domain\NotificationChannel;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Application\OrganizationService;
use Modules\Organizations\Domain\Member;

/* Notification channels and templates beyond email (as CloudBill's). */

beforeEach(function (): void {
    EmailCatalog::sync();
    $this->actingAs(Staff::query()->create(['name' => 'Asha', 'email' => 'asha-ch@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('lists the built-in email channel and adds an SMS relay whose settings are encrypted and kept when left empty', function (): void {
    expect(NotificationChannel::query()->where('adapter', 'mail')->sole()->channel)->toBe('email');
    Livewire::test(ManageNotificationChannels::class)->callAction('create', data: ['code' => 'sms-gw', 'channel' => 'sms', 'adapter' => 'http_relay', 'name' => 'SMS gateway',
        'settings' => ['url' => 'https://sms.example/send', 'secret' => 's3cret', 'sender_id' => 'JEEVCL'], 'is_default' => true, 'status' => true])->assertHasNoActionErrors();
    $sms = NotificationChannel::query()->where('code', 'sms-gw')->sole();
    expect($sms->status)->toBe('active')->and((string) $sms->settings_encrypted)->not->toContain('s3cret')->and($sms->settings()['secret'])->toBe('s3cret');

    Livewire::test(ManageNotificationChannels::class)->callTableAction('edit', $sms, data: ['name' => 'SMS (main)', 'settings' => []])->assertHasNoTableActionErrors();
    expect($sms->refresh()->name)->toBe('SMS (main)')->and($sms->settings()['url'])->toBe('https://sms.example/send');

    Http::fake(['sms.example/*' => Http::response(['id' => 'msg-1'])]);
    Livewire::test(ViewNotificationChannel::class, ['record' => $sms->id])->callAction('test', data: ['to' => '+919820012345'])->assertNotified('Test sent');
    expect(ChannelDelivery::query()->sole()->only(['recipient', 'status', 'provider_message_id']))->toBe(['recipient' => '+919820012345', 'status' => 'sent', 'provider_message_id' => 'msg-1']);
    Http::assertSent(function (Request $r): bool {
        preg_match('/t=(\d+),v1=([0-9a-f]{64})/', $r->header('Platform-Signature')[0] ?? '', $m);

        return $r['to'] === '+919820012345' && $r['sender_id'] === 'JEEVCL' && isset($m[2]) && hash_equals(hash_hmac('sha256', $m[1].'.'.$r->body(), 's3cret'), $m[2]);
    });
});

it('writes a message for a text channel in the template editor, and sends it to those who get the email', function (): void {
    NotificationChannel::query()->create(['code' => 'sms-log', 'name' => 'SMS (log)', 'channel' => 'sms', 'adapter' => 'log', 'is_default' => true, 'status' => 'active']);
    $ready = EmailTemplate::query()->findOrFail('machine.ready');
    Livewire::test(ListEmailTemplates::class)->callTableAction('edit', $ready, data: ['channel' => 'sms', 'language' => 'en', 'text' => '{{brand}}: {{machine}} is ready at {{ip}}.'])
        ->assertHasNoTableActionErrors();
    expect(ChannelTemplate::query()->where('key', 'machine.ready')->sole()->only(['channel', 'locale', 'body']))->toBe(['channel' => 'sms', 'locale' => 'en', 'body' => '{{brand}}: {{machine}} is ready at {{ip}}.'])
        ->and(EmailTemplate::query()->findOrFail('machine.ready')->subject)->toBeNull();   // the email untouched

    $asha = User::factory()->create(['name' => 'Asha', 'mobile' => '+919820012345'])->fresh();
    $org = app(OrganizationService::class)->create($asha, 'Globex');
    app(Notifier::class)->toUser($asha, new PortalMessage(Category::Resources, 'web-01 is ready', 'Running.', '/virtual-machines/1', 'success', $org->id, template: 'machine.ready',
        vars: ['machine' => 'web-01', 'ip' => '203.0.113.10']));
    expect(ChannelDelivery::query()->sole()->only(['recipient', 'body', 'status']))->toBe(['recipient' => '+919820012345', 'body' => 'Jeev Cloud: web-01 is ready at 203.0.113.10.', 'status' => 'sent']);

    // No text for that message, or the person turned these emails off: no SMS either.
    app(Notifier::class)->toUser($asha, new PortalMessage(Category::Resources, 'x', 'y', null, 'info', $org->id, template: 'machine.resized', vars: ['machine' => 'web-01']));
    Member::query()->where('user_id', $asha->id)->update(['notification_preferences' => json_encode(['resources' => ['email' => false, 'portal' => true]])]);
    app(Notifier::class)->toUser($asha, new PortalMessage(Category::Resources, 'x', 'y', null, 'info', $org->id, template: 'machine.ready', vars: ['machine' => 'web-02']));
    expect(ChannelDelivery::query()->count())->toBe(1);

    // Empty text: the message isn't sent on that channel any more.
    Livewire::test(ListEmailTemplates::class)->callTableAction('edit', $ready, data: ['channel' => 'sms', 'language' => 'en', 'text' => '']);
    expect(ChannelTemplate::query()->count())->toBe(0);
});

it('shows both pages', function (): void {
    $this->get('/admin/notification-channels')->assertOk()->assertSee(['Notification channels', 'Email', 'Email delivery']);
    $this->get('/admin/notification-templates')->assertOk()->assertSee(['Notification templates', 'Machine ready', 'Channels']);
    $channel = NotificationChannel::query()->where('adapter', 'mail')->sole();
    $this->get("/admin/notification-channels/{$channel->id}")->assertOk()->assertSee('Settings → Email delivery');
});
