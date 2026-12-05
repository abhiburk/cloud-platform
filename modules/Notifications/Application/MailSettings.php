<?php

declare(strict_types=1);

namespace Modules\Notifications\Application;

use Modules\Site\Application\Settings;
use Modules\Site\Domain\Brand;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * The mail server from Settings → Email delivery (docs/PLATFORM_SETTINGS_PLAN.md §3), overriding .env when switched
 * on. Settings can be switched on only after a test email with exactly those details succeeded (fingerprint).
 */
final readonly class MailSettings
{
    private const string TESTED = 'internal.mail.tested';

    public function __construct(private Settings $settings) {}

    public function enabled(): bool
    {
        return $this->settings->get('mail.custom') === true && $this->settings->get('mail.host') !== '';
    }

    /** @return array{host: string, port: int, encryption: string, username: string, password: string, from_address: string, from_name: string, reply_to: string} */
    public function current(): array
    {
        $all = $this->settings->all();

        return ['host' => (string) $all['mail.host'], 'port' => (int) $all['mail.port'], 'encryption' => (string) $all['mail.encryption'], 'username' => (string) $all['mail.username'],
            'password' => (string) $all['mail.password'], 'from_address' => (string) $all['mail.from_address'], 'from_name' => (string) $all['mail.from_name'], 'reply_to' => (string) $all['mail.reply_to']];
    }

    /** @param array{host: string, port: int, encryption: string, username: string, password: string} $s */
    public static function transport(array $s): EsmtpTransport
    {
        // SSL: TLS from the first byte (465); TLS: STARTTLS when the server offers it (587); none: plain.
        $transport = new EsmtpTransport($s['host'], $s['port'], $s['encryption'] === 'ssl');
        if ($s['encryption'] === 'none') {
            $transport->setAutoTls(false);
        }
        if ($s['username'] !== '') {
            $transport->setUsername($s['username']);
            $transport->setPassword($s['password']);
        }

        return $transport;
    }

    /** @param array{host: string, port: int, encryption: string, username: string, password: string, from_address: string} $s */
    public static function fingerprint(array $s): string
    {
        return hash('sha256', implode("\n", [$s['host'], $s['port'], $s['encryption'], $s['username'], $s['password'], $s['from_address']]));
    }

    public function tested(string $fingerprint): bool
    {
        return hash_equals((string) $this->settings->recall(self::TESTED), $fingerprint);
    }

    /**
     * Sends a test email with these details (throws on failure) and remembers them as tested.
     *
     * @param  array{host: string, port: int, encryption: string, username: string, password: string, from_address: string, from_name: string, reply_to: string}  $s
     */
    public function sendTest(array $s, string $to): void
    {
        $brand = Brand::current()->name;
        $from = $s['from_address'] !== '' ? $s['from_address'] : (string) config('mail.from.address');
        $email = (new Email)->from(new Address($from, $s['from_name'] !== '' ? $s['from_name'] : $brand))->to($to)
            ->subject("Test email from {$brand}")
            ->text("This is a test email from {$brand}'s admin (Settings → Email delivery).\n\nIt arrived, so these mail server details work. Switch on \"Use these settings\" and save to send every email through this server.");
        if ($s['reply_to'] !== '') {
            $email->replyTo($s['reply_to']);
        }
        self::transport($s)->send($email);
        $this->settings->remember(self::TESTED, self::fingerprint($s));
    }

    /** From and reply-to for every email when switched on (an email with its own from keeps it). */
    public function address(Email $email): void
    {
        if (! $this->enabled()) {
            return;
        }
        $s = $this->current();
        $default = (string) config('mail.from.address');
        if ($s['from_address'] !== '' && ($email->getFrom() === [] || $email->getFrom()[0]->getAddress() === $default)) {
            $email->from(new Address($s['from_address'], $s['from_name'] !== '' ? $s['from_name'] : Brand::current()->name));
        }
        if ($s['reply_to'] !== '' && $email->getReplyTo() === []) {
            $email->replyTo($s['reply_to']);
        }
    }
}
