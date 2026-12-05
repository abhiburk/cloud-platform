<?php

declare(strict_types=1);

namespace Modules\Notifications\Infrastructure;

use App\Models\Staff;
use App\Models\StaffRole;
use App\Notifications\StaffAlert;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Modules\Notifications\Application\MailSettings;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * The portal's mailer (docs/PLATFORM_SETTINGS_PLAN.md §3): the SMTP server from Settings when switched on, else the
 * mailer set up in .env. Settings are read on every email, so queue workers follow a change without a restart. A
 * failure with the saved settings alerts admins in the admin (once an hour; not by email, which is what failed).
 */
final class PlatformTransport implements TransportInterface
{
    private ?EsmtpTransport $smtp = null;

    private string $fingerprint = '';

    public function __construct(private readonly MailSettings $settings, private readonly \Closure $fallback) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if (! $this->settings->enabled()) {
            /** @var TransportInterface $fallback */
            $fallback = ($this->fallback)();

            return $fallback->send($message, $envelope);
        }
        $s = $this->settings->current();
        if ($this->smtp === null || $this->fingerprint !== MailSettings::fingerprint($s)) {
            $this->smtp = MailSettings::transport($s);
            $this->fingerprint = MailSettings::fingerprint($s);
        }
        try {
            return $this->smtp->send($message, $envelope);
        } catch (TransportExceptionInterface $e) {
            if (Cache::add('mail.failure_alerted', true, 3600)) {
                Notification::send(Staff::query()->where('is_active', true)->where('role', StaffRole::Admin->value)->get(),
                    new StaffAlert('Emails are failing', 'The mail server in Settings → Email delivery refused an email: '.mb_substr($e->getMessage(), 0, 300), url('/admin/settings'), 'danger', byEmail: false));
            }
            throw $e;
        }
    }

    public function __toString(): string
    {
        return 'platform';
    }
}
