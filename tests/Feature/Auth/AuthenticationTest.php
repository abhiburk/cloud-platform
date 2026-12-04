<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Modules\Site\Domain\LegalDocument;
use PragmaRX\Google2FA\Google2FA;

/* Sign-up, sign-in with the session cookie (Sanctum stateful SPA), two-step sign-in and password reset links. */

beforeEach(function (): void {
    // Published terms make the sign-up box required (Site module).
    LegalDocument::query()->create(['kind' => 'terms', 'title' => 'Terms of service', 'version' => '2026-11', 'content' => '<p>Terms</p>',
        'effective_at' => now()->subDay(), 'published_at' => now()->subDay()]);
    Http::preventStrayRequests();
    Http::fake(['api.pwnedpasswords.com/*' => Http::response('')]);   // the breached-password check finds nothing
    $this->spa = ['Referer' => 'http://cloud-platform.test/', 'Accept' => 'application/json'];
});

function signUp(array $overrides = []): array
{
    return [
        'name' => 'Abhishek Burkule', 'email' => 'Abhishek@Globex.in', 'password' => 'correct horse battery', 'password_confirmation' => 'correct horse battery',
        'country_code' => 'IN', 'mobile' => '+919820012345', 'terms' => true, ...$overrides,
    ];
}

it('signs a user up, stores the email lower-cased and sends the verification email', function (): void {
    Notification::fake();

    $this->postJson('/auth/register', signUp(), $this->spa)->assertCreated();

    $user = User::query()->sole();
    expect($user->email)->toBe('abhishek@globex.in')
        ->and($user->terms_version)->toBe('2026-11')
        ->and($user->email_verified_at)->toBeNull()
        ->and(strlen($user->id))->toBe(36);
    Notification::assertSentTo($user, VerifyEmail::class);

    // Signed in straight away: the SPA can ask who it is.
    $this->getJson('/api/v1/me', $this->spa)->assertOk()->assertJsonPath('data.email', 'abhishek@globex.in')->assertJsonPath('data.email_verified', false);
});

it('takes the browser\'s timezone at sign-up, also by its old name (Asia/Calcutta)', function (): void {
    $this->postJson('/auth/register', signUp(['email' => 'old-zone@example.com', 'timezone' => 'Asia/Calcutta']), $this->spa)->assertCreated();
    expect(User::query()->where('email', 'old-zone@example.com')->value('timezone'))->toBe('Asia/Calcutta');
});

it('refuses a timezone that does not exist', function (): void {
    $this->postJson('/auth/register', signUp(['timezone' => 'Mars/Olympus']), $this->spa)->assertUnprocessable()->assertJsonValidationErrors(['timezone']);
});

it('requires a mobile number in India, the terms and a 12-character password', function (): void {
    $this->postJson('/auth/register', signUp(['mobile' => null, 'terms' => false, 'password' => 'short', 'password_confirmation' => 'short']), $this->spa)
        ->assertUnprocessable()->assertJsonValidationErrors(['mobile', 'terms', 'password']);
    $this->postJson('/auth/register', signUp(['mobile' => '9820012345']), $this->spa)->assertUnprocessable()->assertJsonValidationErrors(['mobile']);

    // Outside India the mobile number is optional.
    $this->postJson('/auth/register', signUp(['country_code' => 'DE', 'mobile' => null]), $this->spa)->assertCreated();
});

it('refuses a second account with the same email in any letter case', function (): void {
    User::factory()->create(['email' => 'abhishek@globex.in']);

    $this->postJson('/auth/register', signUp(), $this->spa)->assertUnprocessable()->assertJsonValidationErrors(['email']);
});

it('signs in with the session cookie, then signs out', function (): void {
    User::factory()->create(['email' => 'priya@globex.in', 'password' => 'correct horse battery']);

    $this->getJson('/api/v1/me', $this->spa)->assertUnauthorized();
    $this->postJson('/auth/login', ['email' => 'Priya@globex.in', 'password' => 'wrong password!!'], $this->spa)->assertUnprocessable();
    $this->postJson('/auth/login', ['email' => 'Priya@globex.in', 'password' => 'correct horse battery'], $this->spa)->assertOk()->assertJsonPath('two_factor', false);
    $this->getJson('/api/v1/me', $this->spa)->assertOk()->assertJsonPath('data.object', 'user');

    $this->postJson('/auth/logout', [], $this->spa)->assertNoContent();
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/v1/me', $this->spa)->assertUnauthorized();
});

it('asks for the authenticator code when two-step sign-in is on', function (): void {
    $google = new Google2FA;
    $secret = $google->generateSecretKey();
    User::factory()->create(['email' => 'meera@globex.in', 'password' => 'correct horse battery'])->forceFill([
        'two_factor_secret' => encrypt($secret), 'two_factor_recovery_codes' => encrypt(json_encode(['recovery-1'])), 'two_factor_confirmed_at' => now(),
    ])->save();

    $this->postJson('/auth/login', ['email' => 'meera@globex.in', 'password' => 'correct horse battery'], $this->spa)->assertOk()->assertJsonPath('two_factor', true);
    $this->getJson('/api/v1/me', $this->spa)->assertUnauthorized();

    $this->postJson('/auth/two-factor-challenge', ['code' => $google->getCurrentOtp($secret)], $this->spa)->assertNoContent();
    $this->getJson('/api/v1/me', $this->spa)->assertOk()->assertJsonPath('data.two_factor_enabled', true);
});

it('emails a password reset link that opens the single-page app', function (): void {
    Notification::fake();
    $user = User::factory()->create(['email' => 'rahul@globex.in']);

    $this->postJson('/auth/forgot-password', ['email' => 'rahul@globex.in'], $this->spa)->assertOk();

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
        $url = $notification->toMail($user)->actionUrl;

        return str_starts_with($url, config('app.frontend_url').'/reset-password?token=') && str_contains($url, 'email=rahul%40globex.in');
    });
});

it('stores timestamps in UTC whatever the database server time zone is', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-30T10:00:00Z'));
    $user = User::factory()->create();

    expect(DB::selectOne('select created_at at time zone \'UTC\' as utc from users where id = ?', [$user->id])->utc)->toStartWith('2026-11-30 10:00:00');
});
