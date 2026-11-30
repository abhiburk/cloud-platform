<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Passkey;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;
use Laravel\Passkeys\Passkeys;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());
        Passkeys::usePasskeyModel(Passkey::class);

        // The reset form lives in the single-page app, not in a Laravel view.
        ResetPassword::createUrlUsing(static fn (CanResetPassword $user, string $token): string => rtrim((string) config('app.frontend_url'), '/')
            .'/reset-password?token='.$token.'&email='.urlencode($user->getEmailForPasswordReset()));
    }
}
