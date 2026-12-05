<?php

declare(strict_types=1);

namespace Modules\Site\Application;

/**
 * Every platform setting (docs/PLATFORM_SETTINGS_PLAN.md §1): its default, how it is edited, its validation and a
 * plain-language explanation (what it means, when to change it). The Settings page shows them by group; a setting
 * without an explanation fails a test.
 *
 * @phpstan-type Setting array{default: mixed, control: string, title: string, meaning: string, use: string, rules: list<string>, example?: string, options?: array<string, string>, secret?: bool, suffix?: string, when?: array{0: string, 1: string}}
 */
final class SettingsRegistry
{
    /** @var array<string, array{title: string, intro: string, icon: string, settings: array<string, Setting>}> */
    /** Languages emails can be written in (English is always there: the default and the fallback). */
    public const array LANGUAGES = ['en' => 'English', 'hi' => 'Hindi', 'mr' => 'Marathi', 'gu' => 'Gujarati', 'ta' => 'Tamil', 'te' => 'Telugu', 'kn' => 'Kannada',
        'ml' => 'Malayalam', 'bn' => 'Bengali', 'ar' => 'Arabic', 'de' => 'German', 'fr' => 'French', 'es' => 'Spanish', 'pt' => 'Portuguese', 'it' => 'Italian',
        'nl' => 'Dutch', 'id' => 'Indonesian', 'ja' => 'Japanese', 'zh' => 'Chinese'];

    public const array GROUPS = [
        'signup' => [
            'title' => 'Sign-up and access',
            'intro' => 'Who can create an account. These apply to new sign-ups, email changes and team invitations; people already here are never cut off.',
            'icon' => 'heroicon-o-user-plus',
            'settings' => [
                'signup.blocked_domains' => ['default' => SignUpRules::DISPOSABLE_DOMAINS, 'control' => 'tags', 'rules' => ['array', 'max:2000'], 'title' => 'Blocked email domains',
                    'meaning' => 'Email addresses at these domains (and their subdomains) can\'t sign up, be invited or become a sign-in email. Starts with about 100 popular disposable-email providers.',
                    'use' => 'Add a domain that sends you fake or abusive sign-ups; remove one you want to allow. "Use default" brings the original list back.', 'example' => 'mailinator.com'],
                'signup.business_email_only' => ['default' => false, 'control' => 'toggle', 'rules' => ['boolean'], 'title' => 'Business email only',
                    'meaning' => 'Also refuse free email providers (Gmail, Yahoo, Outlook, iCloud, Proton and others).', 'use' => 'When you sell only to companies.'],
                'signup.countries_mode' => ['default' => 'all', 'control' => 'select', 'options' => ['all' => 'Every country', 'allow' => 'Only the countries below', 'block' => 'Every country except those below'],
                    'rules' => ['in:all,allow,block'], 'title' => 'Countries served',
                    'meaning' => 'Which countries people can sign up and set up billing from (the country they choose).', 'use' => 'When law, tax or your contracts limit where you can sell.'],
                'signup.countries' => ['default' => [], 'control' => 'countries', 'rules' => ['array'], 'title' => 'Countries',
                    'meaning' => 'The countries the setting above allows or blocks.', 'use' => 'Only used when "Countries served" is not "Every country".'],
                'signup.country_message' => ['default' => 'We don\'t offer service in {country} yet.', 'control' => 'text', 'rules' => ['required', 'string', 'max:200'], 'title' => 'Message for a country not served',
                    'meaning' => 'What someone from a country you don\'t serve sees. {country} is replaced with the country\'s name.', 'use' => 'To point people to a partner or a waiting list.'],
                'signup.check_ip_country' => ['default' => false, 'control' => 'toggle', 'rules' => ['boolean'], 'title' => 'Also check where the visitor is',
                    'meaning' => 'Also refuse sign-ups from a country not served by the visitor\'s location, from Cloudflare\'s CF-IPCountry header.',
                    'use' => 'Only when the portal is behind Cloudflare (otherwise the header is missing and nothing is checked). VPNs can get around it.'],
            ],
        ],
        'languages' => [
            'title' => 'Languages',
            'intro' => 'The languages customers can choose for their emails, in their profile. Write each email\'s translation in Email templates; one without a translation goes in English.',
            'icon' => 'heroicon-o-language',
            'settings' => [
                'email.languages' => ['default' => [], 'control' => 'languages', 'rules' => ['array'], 'title' => 'Email languages besides English',
                    'meaning' => 'Customers can choose one of these (or English) for their emails.', 'use' => 'When you serve customers who prefer another language, and you have translated the emails they get most.'],
            ],
        ],
        'captcha' => [
            'title' => 'Captcha',
            'intro' => 'A robot check on sign-up and forgot password, and on sign-in after repeated failures. Choose the provider in use and enter its keys; only that provider\'s check is shown.',
            'icon' => 'heroicon-o-shield-check',
            'settings' => [
                'captcha.provider' => ['default' => 'none', 'control' => 'select', 'options' => ['none' => 'Off', 'turnstile' => 'Cloudflare Turnstile (recommended)', 'recaptcha_v2' => 'Google reCAPTCHA v2 (checkbox)',
                    'recaptcha_v3' => 'Google reCAPTCHA v3 (invisible)', 'hcaptcha' => 'hCaptcha'], 'rules' => ['in:none,turnstile,recaptcha_v2,recaptcha_v3,hcaptcha'], 'title' => 'Provider in use',
                    'meaning' => 'The one captcha provider the portal uses. It stays off until the chosen provider has both keys.',
                    'use' => 'Before opening sign-ups to the public. Turnstile is free and usually needs no puzzle.'],
                'captcha.turnstile.site_key' => ['default' => '', 'control' => 'text', 'when' => ['captcha.provider', 'turnstile'], 'rules' => ['nullable', 'string', 'max:200'], 'title' => 'Cloudflare Turnstile site key',
                    'meaning' => 'The public key the sign-in pages show the check with.', 'use' => 'Copy it from dash.cloudflare.com → Turnstile. Add your portal\'s domain to the site there.'],
                'captcha.turnstile.secret' => ['default' => '', 'control' => 'password', 'secret' => true, 'when' => ['captcha.provider', 'turnstile'], 'rules' => ['nullable', 'string', 'max:200'], 'title' => 'Cloudflare Turnstile secret key',
                    'meaning' => 'The private key the portal checks answers with. Stored encrypted and never shown again.', 'use' => 'Copy it from dash.cloudflare.com → Turnstile; leave empty to keep the saved one. "Test the secret key" checks it with the provider.'],
                'captcha.recaptcha_v2.site_key' => ['default' => '', 'control' => 'text', 'when' => ['captcha.provider', 'recaptcha_v2'], 'rules' => ['nullable', 'string', 'max:200'], 'title' => 'reCAPTCHA v2 site key',
                    'meaning' => 'The public key the sign-in pages show the check with.', 'use' => 'Copy it from google.com/recaptcha/admin (type: v2 checkbox). Add your portal\'s domain to the site there.'],
                'captcha.recaptcha_v2.secret' => ['default' => '', 'control' => 'password', 'secret' => true, 'when' => ['captcha.provider', 'recaptcha_v2'], 'rules' => ['nullable', 'string', 'max:200'], 'title' => 'reCAPTCHA v2 secret key',
                    'meaning' => 'The private key the portal checks answers with. Stored encrypted and never shown again.', 'use' => 'Copy it from google.com/recaptcha/admin (type: v2 checkbox); leave empty to keep the saved one. "Test the secret key" checks it with the provider.'],
                'captcha.recaptcha_v3.site_key' => ['default' => '', 'control' => 'text', 'when' => ['captcha.provider', 'recaptcha_v3'], 'rules' => ['nullable', 'string', 'max:200'], 'title' => 'reCAPTCHA v3 site key',
                    'meaning' => 'The public key the sign-in pages show the check with.', 'use' => 'Copy it from google.com/recaptcha/admin (type: v3). Add your portal\'s domain to the site there.'],
                'captcha.recaptcha_v3.secret' => ['default' => '', 'control' => 'password', 'secret' => true, 'when' => ['captcha.provider', 'recaptcha_v3'], 'rules' => ['nullable', 'string', 'max:200'], 'title' => 'reCAPTCHA v3 secret key',
                    'meaning' => 'The private key the portal checks answers with. Stored encrypted and never shown again.', 'use' => 'Copy it from google.com/recaptcha/admin (type: v3); leave empty to keep the saved one. "Test the secret key" checks it with the provider.'],
                'captcha.hcaptcha.site_key' => ['default' => '', 'control' => 'text', 'when' => ['captcha.provider', 'hcaptcha'], 'rules' => ['nullable', 'string', 'max:200'], 'title' => 'hCaptcha site key',
                    'meaning' => 'The public key the sign-in pages show the check with.', 'use' => 'Copy it from dashboard.hcaptcha.com → Sites. Add your portal\'s domain to the site there.'],
                'captcha.hcaptcha.secret' => ['default' => '', 'control' => 'password', 'secret' => true, 'when' => ['captcha.provider', 'hcaptcha'], 'rules' => ['nullable', 'string', 'max:200'], 'title' => 'hCaptcha secret key',
                    'meaning' => 'The private key the portal checks answers with. Stored encrypted and never shown again.', 'use' => 'Copy it from dashboard.hcaptcha.com → Sites; leave empty to keep the saved one. "Test the secret key" checks it with the provider.'],
                'captcha.recaptcha_v3.min_score' => ['default' => '0.5', 'control' => 'select', 'when' => ['captcha.provider', 'recaptcha_v3'], 'options' => ['0.3' => '0.3 (lenient)', '0.5' => '0.5 (Google\'s default)', '0.7' => '0.7 (strict)', '0.9' => '0.9 (very strict)'],
                    'rules' => ['in:0.3,0.5,0.7,0.9'], 'title' => 'reCAPTCHA v3 minimum score', 'meaning' => 'reCAPTCHA v3 scores each visit from 0 (a bot) to 1 (a person); lower scores are refused.',
                    'use' => 'Raise it if bots still get through; lower it if real people are refused.'],
                'captcha.sign_in_after' => ['default' => 3, 'control' => 'number', 'rules' => ['integer', 'min:0', 'max:20'], 'suffix' => 'failed attempts', 'title' => 'Ask at sign-in after',
                    'meaning' => 'Sign-in asks for the check after this many failed attempts for the same email or from the same address (in 30 minutes). 0: always.',
                    'use' => 'Lower it if you see password-guessing; 0 asks everyone.'],
                'captcha.fail_open' => ['default' => false, 'control' => 'toggle', 'rules' => ['boolean'], 'title' => 'Let people through if the provider is down',
                    'meaning' => 'Off: when the provider can\'t be reached, sign-ups and checks are refused ("try again"). On: they go through without the check.',
                    'use' => 'Turn on if a provider outage blocking sign-ups costs you more than a few unchecked ones.'],
            ],
        ],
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
