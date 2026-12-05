<?php

declare(strict_types=1);

namespace Modules\Site\Application;

/**
 * Every platform setting (docs/PLATFORM_SETTINGS_PLAN.md §1): its default, how it is edited, its validation and a
 * plain-language explanation (what it means, when to change it). The Settings page shows them by group; a setting
 * without an explanation fails a test.
 *
 * @phpstan-type Setting array{default: mixed, control: string, title: string, meaning: string, use: string, rules: list<string>, example?: string, options?: array<string, string>, secret?: bool, suffix?: string}
 */
final class SettingsRegistry
{
    /** @var array<string, array{title: string, intro: string, icon: string, settings: array<string, Setting>}> */
    public const array GROUPS = [
        'email' => [
            'title' => 'Email delivery',
            'intro' => 'The mail server the portal sends its emails through. Off: the server set up on installation (.env). Send a test email with the new details before switching them on.',
            'icon' => 'heroicon-o-envelope',
            'settings' => [
                'mail.custom' => ['default' => false, 'control' => 'toggle', 'rules' => ['boolean'], 'title' => 'Use these settings',
                    'meaning' => 'Send every email (customers and staff) through the mail server below instead of the one set up on installation.',
                    'use' => 'When you move to your own mail provider (SES, Mailgun, Postmark, Google Workspace, Zoho…). It can be switched on only after a test email with these details succeeds.'],
                'mail.host' => ['default' => '', 'control' => 'text', 'rules' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.-]*$/'], 'title' => 'SMTP server',
                    'meaning' => 'The address of your provider\'s SMTP server.', 'use' => 'Copy it from your mail provider\'s SMTP page.', 'example' => 'smtp.eu.mailgun.org'],
                'mail.port' => ['default' => 587, 'control' => 'number', 'rules' => ['integer', 'min:1', 'max:65535'], 'title' => 'Port',
                    'meaning' => 'The server\'s port: usually 587 (with TLS) or 465 (SSL).', 'use' => 'Only if your provider says so.'],
                'mail.encryption' => ['default' => 'tls', 'control' => 'select', 'options' => ['tls' => 'TLS (STARTTLS, port 587)', 'ssl' => 'SSL (port 465)', 'none' => 'None (not recommended)'],
                    'rules' => ['in:tls,ssl,none'], 'title' => 'Encryption', 'meaning' => 'How the connection to the server is protected.', 'use' => 'Match your provider: TLS for port 587, SSL for 465.'],
                'mail.username' => ['default' => '', 'control' => 'text', 'rules' => ['nullable', 'string', 'max:255'], 'title' => 'Username',
                    'meaning' => 'The SMTP user name (often an email address or an API user).', 'use' => 'From your mail provider.'],
                'mail.password' => ['default' => '', 'control' => 'password', 'secret' => true, 'rules' => ['nullable', 'string', 'max:500'], 'title' => 'Password',
                    'meaning' => 'The SMTP password or key. Stored encrypted and never shown again.', 'use' => 'From your mail provider; leave empty to keep the saved one.'],
                'mail.from_address' => ['default' => '', 'control' => 'email', 'rules' => ['nullable', 'email', 'max:255'], 'title' => 'From address',
                    'meaning' => 'The address emails come from. Your provider must allow sending from it (a verified domain).', 'use' => 'Use an address on your own domain.', 'example' => 'no-reply@example.com'],
                'mail.from_name' => ['default' => '', 'control' => 'text', 'rules' => ['nullable', 'string', 'max:100'], 'title' => 'From name',
                    'meaning' => 'The sender name people see. Empty: your product name (Branding).', 'use' => 'When emails should show another name, such as "Acme Cloud Support".'],
                'mail.reply_to' => ['default' => '', 'control' => 'email', 'rules' => ['nullable', 'email', 'max:255'], 'title' => 'Reply-to address',
                    'meaning' => 'Where replies to the portal\'s emails go. Empty: to the from address.', 'use' => 'When replies should reach your support inbox.', 'example' => 'support@example.com'],
            ],
        ],
    ];

    /** @return array<string, Setting> every setting by key */
    public static function all(): array
    {
        $all = [];
        foreach (self::GROUPS as $group) {
            $all = [...$all, ...$group['settings']];
        }

        return $all;
    }

    /** @return Setting */
    public static function find(string $key): array
    {
        return self::all()[$key] ?? throw new \InvalidArgumentException("Unknown setting {$key}.");
    }
}
