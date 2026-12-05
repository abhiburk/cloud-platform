<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use Modules\Notifications\Domain\InboxNotification;
use Modules\Site\Application\Languages;

/**
 * A person who signs in to the portal. Emails are stored lower-cased; two-step sign-in (TOTP) and passkeys come from
 * Fortify. Belonging to organizations arrives in slice 2.
 *
 * @property string $id
 * @property string $name
 * @property string $email
 * @property string|null $country_code
 * @property string|null $mobile
 * @property string|null $timezone
 * @property string|null $locale the language of their emails
 * @property string|null $avatar_path
 * @property array<string, bool>|null $preferences
 * @property list<string>|null $sign_in_devices devices signed in from ("Chrome on macOS"), newest last, to tell a new one
 * @property string|null $current_organization_id
 * @property CarbonImmutable|null $email_verified_at
 * @property CarbonImmutable|null $two_factor_confirmed_at
 */
#[Fillable(['name', 'email', 'password', 'country_code', 'mobile', 'timezone', 'terms_accepted_at', 'terms_version'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable implements HasLocalePreference, MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasUuids, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'immutable_datetime',
            'preferences' => 'array', 'sign_in_devices' => 'array',
            'terms_accepted_at' => 'immutable_datetime',
            'two_factor_confirmed_at' => 'immutable_datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * The inbox, newest first; written to the microsecond (InboxNotification) so entries of the same second keep
     * their order.
     *
     * @return MorphMany<InboxNotification, $this>
     */
    public function notifications(): MorphMany
    {
        return $this->morphMany(InboxNotification::class, 'notifiable')->latest();
    }

    /** The language of their emails (Account → Profile), when it is still offered; else English. */
    public function preferredLocale(): ?string
    {
        $locale = $this->getAttribute('locale');

        return is_string($locale) && array_key_exists($locale, app(Languages::class)->offered()) ? $locale : 'en';
    }
}
