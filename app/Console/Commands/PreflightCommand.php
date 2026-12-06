<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Catalog\Domain\Region;
use Modules\Infrastructure\Domain\Connection;
use Modules\Notifications\Application\MailSettings;
use Modules\Site\Application\Captcha;
use Throwable;

/**
 * Release preflight (docs/DEPLOYMENT.md): checks that the running configuration is safe to serve customers. Run after
 * every deploy, before switching traffic (`docker compose run --rm release` does). Exits 1 on any failure; warnings
 * don't fail.
 */
final class PreflightCommand extends Command
{
    protected $signature = 'platform:preflight {--allow-non-production : Run the checks outside APP_ENV=production}';

    protected $description = 'Check that configuration, CloudBill, clouds and build artefacts are production-ready';

    /** @var list<array{0: string, 1: 'ok'|'warn'|'fail', 2: string}> */
    private array $results = [];

    public function handle(CloudBillClient $cloudBill): int
    {
        if (! app()->isProduction() && ! $this->option('allow-non-production')) {
            $this->error('APP_ENV is not production. Use --allow-non-production to check anyway.');

            return self::FAILURE;
        }
        $this->check('Production environment', app()->isProduction(), 'Set APP_ENV=production.');
        $this->check('Debug off', config('app.debug') !== true, 'Set APP_DEBUG=false: errors would show code and settings.');
        $this->check('Application key', filled(config('app.key')), 'Set APP_KEY (php artisan key:generate --show).');
        $this->check('HTTPS address', str_starts_with((string) config('app.url'), 'https://'), 'Set APP_URL to the https:// address customers use.');
        $this->check('Secure session cookie', config('session.secure') === true, 'Set SESSION_SECURE_COOKIE=true.');

        $this->check('Database', $this->attempt(static fn (): bool => DB::select('select 1') !== []), 'The database does not answer: check DB_*.');
        $this->check('Migrations', $this->attempt(fn (): bool => $this->pendingMigrations() === 0), 'Run php artisan migrate --force.');

        $this->check('CloudBill configured', $cloudBill->isConfigured(), 'Set CLOUDBILL_URL and CLOUDBILL_API_KEY.');
        $this->check('CloudBill answers', $cloudBill->isConfigured() && $this->attempt(static fn (): bool => $cloudBill->get('me') !== []), 'CloudBill refused or did not answer GET /me with this key.');
        $this->check('CloudBill webhooks signed', filled(config('cloudbill.webhook_secret')), 'Set CLOUDBILL_WEBHOOK_SECRET (the secret of the platform\'s endpoint in CloudBill).');

        // Mail goes through the platform mailer, which uses Settings → Email delivery or else the .env mailer.
        $mailer = (string) (config('mail.env_mailer') ?? config('mail.default'));
        $this->check('Email delivery', app(MailSettings::class)->enabled() || ! in_array($mailer, ['log', 'array'], true),
            "Mail goes to '{$mailer}': set MAIL_* or Settings → Email delivery (sign-up verification needs email).");
        $this->check('Admin two-factor sign-in', config('platform.admin.mfa_required') === true, 'ADMIN_MFA_REQUIRED must not be false: staff reach every customer.');
        $this->check('Trusted proxies', trim((string) config('app.trusted_proxies', '')) !== '',
            'Set TRUSTED_PROXIES to the TLS proxy / load balancer (e.g. 172.16.0.0/12 for Docker): otherwise every request seems to come from it.', warnOnly: true);
        $this->check('Sign-up robot check', app(Captcha::class)->provider() !== null, 'Choose a captcha provider in Settings → Sign-up.', warnOnly: true);

        $this->check('Portal built', is_file(public_path('app/index.html')), 'public/app/index.html is missing: build the frontend (npm run build-only).');
        $this->check('Admin assets', is_dir(public_path('js/filament')) && is_dir(public_path('css/filament')), 'Run php artisan filament:assets.');
        $this->check('Storage writable', is_writable(storage_path('app')) && is_writable(storage_path('framework')), 'storage/ must be writable by the web user.');
        $this->check('Uploads served', is_link(public_path('storage')) || is_dir(public_path('storage')), 'Run php artisan storage:link.');

        $simulated = Region::query()->offered()->whereIn('connection_id', Connection::query()->where('simulated', true)->select('id'))->pluck('name')->all();
        $this->check('No simulated regions offered', $simulated === [], 'Turn these regions off (they run on the simulated cloud): '.implode(', ', $simulated).'.');
        $this->check('A cloud connected', Connection::query()->where('simulated', false)->where('is_active', true)->where('status', 'connected')->exists(),
            'No active cloud connection passed its last check: Infrastructure → Clouds → Check.', warnOnly: true);

        $this->table(['Check', 'Result', 'Fix'], array_map(static fn (array $r): array => [$r[0], $r[1] === 'fail' ? 'FAIL' : $r[1], $r[1] === 'ok' ? '' : $r[2]], $this->results));
        $failed = count(array_filter($this->results, static fn (array $r): bool => $r[1] === 'fail'));
        $failed === 0 ? $this->components->info('Preflight passed.') : $this->components->error("{$failed} check(s) failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function check(string $name, bool $ok, string $fix, bool $warnOnly = false): void
    {
        $this->results[] = [$name, $ok ? 'ok' : ($warnOnly ? 'warn' : 'fail'), $fix];
    }

    private function attempt(callable $check): bool
    {
        try {
            return (bool) $check();
        } catch (Throwable) {
            return false;
        }
    }

    private function pendingMigrations(): int
    {
        $migrator = app(Migrator::class);
        $ran = $migrator->getRepository()->getRan();
        $files = $migrator->getMigrationFiles(array_merge([database_path('migrations')], $migrator->paths()));

        return count(array_diff(array_keys($files), $ran));
    }
}
