<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Passkey;
use App\Models\PersonalAccessToken;
use App\Models\Staff;
use App\Models\User;
use App\Support\AdminAudit;
use App\Support\OrganizationTeardown;
use App\Support\TrustedProxies;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Filament\Facades\Filament;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Verified;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passkeys\Passkeys;
use Laravel\Sanctum\Sanctum;
use Modules\Billing\Contracts\ResourceTeardown;
use Modules\Notifications\Application\EmailTemplates;
use Modules\Notifications\Application\MailSettings;
use Modules\Notifications\Infrastructure\PlatformTransport;
use Modules\Notifications\Messages\TemplatedEmail;
use Modules\Site\Application\Captcha;
use Modules\Site\Domain\Brand;
use Symfony\Component\Mailer\Transport\TransportInterface;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Staff terminations delete across Compute, Storage and Network, so the app layer composes them for Billing.
        $this->app->bind(ResourceTeardown::class, OrganizationTeardown::class);
    }

    public function boot(): void
    {
        TrustedProxies::apply();   // before any request is handled
        Model::shouldBeStrict(! $this->app->isProduction());
        AdminAudit::register();   // what staff change in the admin (docs/ADMIN_PLAN.md §7.3)

        // Email delivery: the mail server in Settings overrides .env when switched on (docs/PLATFORM_SETTINGS_PLAN.md §3).
        if (config('mail.default') !== 'platform') {
            config(['mail.env_mailer' => config('mail.default'), 'mail.default' => 'platform', 'mail.mailers.platform' => ['transport' => 'platform']]);
        }
        Mail::extend('platform', static fn (): PlatformTransport => new PlatformTransport(app(MailSettings::class),
            static fn (): TransportInterface => Mail::mailer(is_string($m = config('mail.env_mailer')) ? $m : 'log')->getSymfonyTransport()));
        Event::listen(MessageSending::class, static function (MessageSending $event): void {
            app(MailSettings::class)->address($event->message);
        });
        Passkeys::usePasskeyModel(Passkey::class);

        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
        RateLimiter::for('api-tokens', static function (Request $request): Limit {
            $token = $request->bearerToken() === null ? null : $request->user('sanctum')?->currentAccessToken();

            return $token instanceof PersonalAccessToken ? Limit::perMinute(120)->by('token:'.$token->id) : Limit::none();
        });

        // The customer API docs (/docs/api): public, customer endpoints only (not CloudBill's webhook), Bearer tokens.
        Gate::define('viewApiDocs', static fn (?object $user = null): bool => true);
        Scramble::configure()
            ->routes(static fn (Route $route): bool => str_starts_with($route->uri(), 'api/v1/') && $route->getName() !== 'api.v1.webhooks.cloudbill')
            ->afterOpenApiGenerated(static function (OpenApi $openApi): void {
                $scheme = SecurityScheme::http('bearer');
                if ($scheme instanceof SecurityScheme) {
                    $scheme->setDescription('An API token from Developers in the portal. It works for one organization, with the access chosen when it was made.');
                    $openApi->secure($scheme);
                }
            });

        // The reset form lives in the single-page app, not in a Laravel view.
        ResetPassword::createUrlUsing(static fn (CanResetPassword $user, string $token): string => rtrim((string) config('app.frontend_url'), '/')
            .'/reset-password?token='.$token.'&email='.urlencode($user->getEmailForPasswordReset()));

        // Account emails from their templates (docs/PLATFORM_SETTINGS_PLAN.md §2). Staff's reset (Filament's notification
        // shares this hook) links to the admin; customers' to the portal.
        ResetPassword::toMailUsing(static function (object $notifiable, string $token): MailMessage {
            $staff = $notifiable instanceof Staff;
            $email = $notifiable instanceof CanResetPassword ? $notifiable->getEmailForPasswordReset() : '';
            $panel = Filament::getPanel('admin');
            $url = $staff && $panel !== null ? $panel->getResetPasswordUrl($token, $notifiable)
                : rtrim((string) config('app.frontend_url'), '/').'/reset-password?token='.$token.'&email='.urlencode($email);

            return EmailTemplates::mail('auth.password_reset', ['name' => (string) ($notifiable->name ?? ''), 'email' => $email,
                'expires_minutes' => config()->integer('auth.passwords.'.($staff ? 'staff' : 'users').'.expire', 60)], ['Choose a new password', $url]);
        });
        VerifyEmail::toMailUsing(static fn (object $notifiable, string $url): MailMessage => EmailTemplates::mail('auth.verify_email', [
            'name' => (string) ($notifiable->name ?? ''), 'email' => (string) ($notifiable->email ?? ''), 'expires_minutes' => config()->integer('auth.verification.expire', 60)],
            ['Confirm email address', $url]));
        // Captcha at sign-in after failed attempts (Settings → Captcha): counted per email and per address.
        Event::listen(Failed::class, static fn (Failed $event) => app(Captcha::class)->failed(mb_strtolower((string) ($event->credentials['email'] ?? '')), request()->ip()));
        Event::listen(Login::class, static fn (Login $event) => app(Captcha::class)->succeeded(mb_strtolower((string) ($event->user->email ?? '')), request()->ip()));

        // Welcome once, when the address is first confirmed after signing up (not after changing the sign-in email).
        Event::listen(Verified::class, static function (Verified $event): void {
            $user = $event->user;
            if ($user instanceof User && DB::table('users')->where('id', $user->getKey())->whereNull('welcomed_at')->update(['welcomed_at' => now()]) === 1) {
                $user->notify(new TemplatedEmail('account.welcome', ['name' => $user->name], ['Open '.Brand::current()->name, rtrim((string) config('app.frontend_url'), '/').'/']));
            }
        });
    }
}
