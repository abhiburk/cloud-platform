<?php

declare(strict_types=1);

namespace Modules\Notifications\Listeners;

use App\Models\User;
use App\Support\Device;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Events\Dispatcher;
use Laravel\Fortify\Events\PasswordUpdatedViaController;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;

/** Security notices: always sent, to the person only (not tied to an organization). */
final readonly class SecurityNotices
{
    private const int REMEMBERED_DEVICES = 20;

    public function __construct(private Notifier $notifier) {}

    /** A sign-in from a browser and system not seen before. The very first sign-in (sign-up) only records it. */
    public function signedIn(Login $event): void
    {
        if (! $event->user instanceof User || request()->userAgent() === null) {
            return;
        }
        $user = $event->user;
        $device = Device::label((string) request()->userAgent());
        $known = $user->sign_in_devices ?? [];
        if (in_array($device, $known, true)) {
            return;
        }
        $user->forceFill(['sign_in_devices' => array_slice([...$known, $device], -self::REMEMBERED_DEVICES)])->saveQuietly();
        if ($known !== []) {
            $this->send($user, 'New sign-in to your account', "Someone signed in from {$device} (".request()->ip().') at '.now()->toDayDateTimeString().' UTC.', '/account/devices', 'warning',
                'security.new_sign_in', ['device' => $device, 'ip' => (string) request()->ip(), 'time' => now()->toDayDateTimeString().' UTC']);
        }
    }

    public function passwordChanged(PasswordUpdatedViaController|PasswordReset $event): void
    {
        if ($event->user instanceof User) {
            $this->send($event->user, 'Your password was changed', 'The password for your account was changed.', '/account/password', 'warning', 'security.password_changed');
        }
    }

    public function twoStepOn(TwoFactorAuthenticationConfirmed $event): void
    {
        $this->send($event->user, 'Two-step sign-in is on', 'Signing in now also asks for a code from your authenticator app.', '/account/two-step', 'success', 'security.two_step_on');
    }

    public function twoStepOff(TwoFactorAuthenticationDisabled $event): void
    {
        $this->send($event->user, 'Two-step sign-in was turned off', 'Signing in no longer asks for a code from your authenticator app.', '/account/two-step', 'warning', 'security.two_step_off');
    }

    public function passkeyAdded(PasskeyRegistered $event): void
    {
        if ($event->user instanceof User) {
            $this->send($event->user, 'A passkey was added', "The passkey \"{$event->passkey->name}\" can now sign in to your account.", '/account/passkeys', 'warning',
                'security.passkey_added', ['passkey' => $event->passkey->name]);
        }
    }

    public function passkeyRemoved(PasskeyDeleted $event): void
    {
        if ($event->user instanceof User) {
            $this->send($event->user, 'A passkey was removed', 'A passkey can no longer sign in to your account.', '/account/passkeys', 'info', 'security.passkey_removed');
        }
    }

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(Login::class, [self::class, 'signedIn']);
        $events->listen([PasswordUpdatedViaController::class, PasswordReset::class], [self::class, 'passwordChanged']);
        $events->listen(TwoFactorAuthenticationConfirmed::class, [self::class, 'twoStepOn']);
        $events->listen(TwoFactorAuthenticationDisabled::class, [self::class, 'twoStepOff']);
        $events->listen(PasskeyRegistered::class, [self::class, 'passkeyAdded']);
        $events->listen(PasskeyDeleted::class, [self::class, 'passkeyRemoved']);
    }

    /**
     * @param  'info'|'success'|'warning'|'danger'  $level
     * @param  array<string, string>  $vars
     */
    private function send(User $user, string $title, string $body, string $link, string $level, string $template, array $vars = []): void
    {
        $this->notifier->toUser($user, new PortalMessage(Category::Security, $title, $body, $link, $level, template: $template, vars: $vars));
    }
}
