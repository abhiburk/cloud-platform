<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Passkey;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Laravel\Passkeys\Passkeys;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());
        Passkeys::usePasskeyModel(Passkey::class);

        // API docs (/docs/api) everywhere except production.
        Gate::define('viewApiDocs', fn (?object $user = null): bool => ! $this->app->isProduction());

        // The reset form lives in the single-page app, not in a Laravel view.
        ResetPassword::createUrlUsing(static fn (CanResetPassword $user, string $token): string => rtrim((string) config('app.frontend_url'), '/')
            .'/reset-password?token='.$token.'&email='.urlencode($user->getEmailForPasswordReset()));
    }
}
