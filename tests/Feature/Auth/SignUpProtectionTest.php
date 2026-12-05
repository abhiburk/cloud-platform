<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Modules\Organizations\Application\OrganizationService;
use Modules\Site\Application\Captcha;
use Modules\Site\Application\Settings;
use Modules\Site\Application\SignUpRules;

/* Sign-up protection (docs/PLATFORM_SETTINGS_PLAN.md §4–6): blocked domains, countries served, captcha. */

beforeEach(function (): void {
    Notification::fake();
    Http::preventStrayRequests();
    Http::fake(['api.pwnedpasswords.com/*' => Http::response('')]);
    $this->spa = ['Referer' => 'http://cloud-platform.test/', 'Accept' => 'application/json'];
});

function guardedSignUp(array $overrides = []): array
{
    return ['name' => 'Asha Rao', 'email' => 'asha@globex.in', 'password' => 'correct horse battery', 'password_confirmation' => 'correct horse battery',
        'country_code' => 'DE', 'mobile' => null, 'terms' => true, ...$overrides];
}

it('refuses disposable addresses (and their subdomains) by default, free providers only when asked', function (): void {
    $this->postJson('/auth/register', guardedSignUp(['email' => 'x@mailinator.com']), $this->spa)->assertUnprocessable()
        ->assertJsonPath('errors.email.0', "Please use another email address: addresses at mailinator.com can't be used here.");
    $this->postJson('/auth/register', guardedSignUp(['email' => 'x@eu.yopmail.com']), $this->spa)->assertUnprocessable()->assertJsonValidationErrors(['email']);
    $this->postJson('/auth/register', guardedSignUp(['email' => 'asha@gmail.com']), $this->spa)->assertCreated();
    auth('web')->logout();

    app(Settings::class)->set(['signup.business_email_only' => true, 'signup.blocked_domains' => ['spam.example']], null);
    expect(app(SignUpRules::class)->emailRefusal('ravi@yahoo.com'))->toBe('Please use your work email address.')
        ->and(app(SignUpRules::class)->emailRefusal('x@mailinator.com'))->toBeNull()   // staff removed it from the list
        ->and(app(SignUpRules::class)->emailRefusal('x@mail.spam.example'))->not->toBeNull();

    // Inviting, and changing the sign-in email, check it too; people already here keep their address.
    $owner = User::factory()->create(['email' => 'owner@gmail.com'])->fresh();
    $org = app(OrganizationService::class)->create($owner, 'Globex');
    $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/invitations", ['email' => 'ravi@outlook.com', 'role' => 'member'])->assertUnprocessable()->assertJsonValidationErrors(['email']);
    $this->actingAs($owner)->putJson('/auth/user/profile-information', ['name' => 'Asha', 'email' => 'asha@hotmail.com'], $this->spa)->assertUnprocessable();
    $this->actingAs($owner)->putJson('/auth/user/profile-information', ['name' => 'Owner R', 'email' => 'owner@gmail.com'], $this->spa)->assertOk();   // unchanged: kept
});

it('serves only the countries chosen, by the country given and, when on, where the visitor is', function (): void {
    app(Settings::class)->set(['signup.countries_mode' => 'allow', 'signup.countries' => ['IN', 'DE']], null);
    $this->postJson('/auth/register', guardedSignUp(['country_code' => 'FR']), $this->spa)->assertUnprocessable()
        ->assertJsonPath('errors.country_code.0', "We don't offer service in France yet.");
    $this->postJson('/auth/register', guardedSignUp(['email' => 'a@globex.de', 'country_code' => 'DE']), $this->spa)->assertCreated();
    auth('web')->logout();

    app(Settings::class)->set(['signup.check_ip_country' => true], null);
    $this->postJson('/auth/register', guardedSignUp(['email' => 'b@globex.de']), [...$this->spa, 'CF-IPCountry' => 'FR'])->assertUnprocessable()->assertJsonValidationErrors(['country_code']);
    $this->postJson('/auth/register', guardedSignUp(['email' => 'c@globex.de']), [...$this->spa, 'CF-IPCountry' => 'XX'])->assertCreated();   // unknown location: not refused

    app(Settings::class)->set(['signup.countries_mode' => 'block', 'signup.countries' => ['FR'], 'signup.check_ip_country' => false], null);
    expect(app(SignUpRules::class)->countryRefusal('FR'))->not->toBeNull()->and(app(SignUpRules::class)->countryRefusal('US'))->toBeNull();
});

it('asks for the robot check at sign-up and forgot password, and at sign-in after failures', function (): void {
    expect(app(Captcha::class)->public()['provider'])->toBeNull();   // off by default
    app(Settings::class)->set(['captcha.provider' => 'turnstile', 'captcha.turnstile.site_key' => '0x4AAA-site', 'captcha.turnstile.secret' => '0x4AAA-secret'], null);
    $this->getJson('/api/v1/site')->assertJsonPath('data.captcha', ['provider' => 'turnstile', 'site_key' => '0x4AAA-site', 'sign_in_after' => 3])
        ->assertDontSee('0x4AAA-secret');

    $down = false;
    Http::fake(['challenges.cloudflare.com/*' => function ($request) use (&$down) {
        return $down ? Http::response('', 503) : Http::response(['success' => $request['response'] === 'good' && $request['secret'] === '0x4AAA-secret']);
    }]);
    $this->postJson('/auth/register', guardedSignUp(), $this->spa)->assertUnprocessable()->assertJsonPath('errors.captcha.0', 'Please confirm you are not a robot.');
    $this->postJson('/auth/register', guardedSignUp(['captcha_token' => 'bad']), $this->spa)->assertUnprocessable()->assertJsonValidationErrors(['captcha']);
    $this->postJson('/auth/register', guardedSignUp(['captcha_token' => 'good']), $this->spa)->assertCreated();
    auth()->guard('web')->logout();
    $this->postJson('/auth/forgot-password', ['email' => 'asha@globex.in'], $this->spa)->assertUnprocessable()->assertJsonValidationErrors(['captcha']);
    $this->postJson('/auth/forgot-password', ['email' => 'asha@globex.in', 'captcha_token' => 'good'], $this->spa)->assertOk();

    // Sign-in: free until 3 failures for that email, then the check.
    foreach (range(1, 3) as $i) {
        $this->postJson('/auth/login', ['email' => 'asha@globex.in', 'password' => 'wrong password!!'], $this->spa)->assertUnprocessable()->assertJsonMissingValidationErrors(['captcha']);
    }
    $this->postJson('/auth/login', ['email' => 'asha@globex.in', 'password' => 'correct horse battery'], $this->spa)->assertUnprocessable()->assertJsonValidationErrors(['captcha']);
    $this->postJson('/auth/login', ['email' => 'asha@globex.in', 'password' => 'correct horse battery', 'captcha_token' => 'good'], $this->spa)->assertOk();

    // The provider down: refused, unless staff chose to let people through.
    $down = true;
    expect(app(Captcha::class)->verify('good', '1.2.3.4'))->toBeFalse();
    app(Settings::class)->set(['captcha.fail_open' => true], null);
    expect(app(Captcha::class)->verify('good', '1.2.3.4'))->toBeTrue();
});

it('tells a wrong secret key from a right one', function (): void {
    Http::fake(['www.google.com/recaptcha/*' => fn ($request) => Http::response(['success' => false,
        'error-codes' => [$request['secret'] === 'right' ? 'invalid-input-response' : 'invalid-input-secret']])]);
    expect(Captcha::testSecret('recaptcha_v2', 'right')['ok'])->toBeTrue()->and(Captcha::testSecret('recaptcha_v2', 'wrong')['ok'])->toBeFalse();
});
