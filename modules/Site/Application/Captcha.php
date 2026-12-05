<?php

declare(strict_types=1);

namespace Modules\Site\Application;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Captcha (docs/PLATFORM_SETTINGS_PLAN.md §6), from Settings → Captcha: the provider in use (Cloudflare Turnstile,
 * Google reCAPTCHA v2 or v3, hCaptcha; off by default) with its keys. Asked at sign-up and forgot password, and at
 * sign-in after a few failed attempts for that email or address. Tokens are checked with the provider; if it can't
 * be reached, the attempt is refused unless "let people through" is on.
 */
final readonly class Captcha
{
    public const array PROVIDERS = ['turnstile' => 'Cloudflare Turnstile', 'recaptcha_v2' => 'Google reCAPTCHA v2 (checkbox)',
        'recaptcha_v3' => 'Google reCAPTCHA v3 (invisible, score)', 'hcaptcha' => 'hCaptcha'];

    private const array VERIFY = ['turnstile' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify', 'recaptcha_v2' => 'https://www.google.com/recaptcha/api/siteverify',
        'recaptcha_v3' => 'https://www.google.com/recaptcha/api/siteverify', 'hcaptcha' => 'https://api.hcaptcha.com/siteverify'];

    public function __construct(private Settings $settings) {}

    public function provider(): ?string
    {
        $provider = $this->settings->get('captcha.provider');

        return is_string($provider) && isset(self::PROVIDERS[$provider]) && $this->siteKey($provider) !== '' && $this->secret($provider) !== '' ? $provider : null;
    }

    /** @return array{provider: string|null, site_key: string|null, sign_in_after: int} what the portal's screens need (no secrets) */
    public function public(): array
    {
        $provider = $this->provider();

        return ['provider' => $provider, 'site_key' => $provider === null ? null : $this->siteKey($provider), 'sign_in_after' => (int) $this->settings->get('captcha.sign_in_after')];
    }

    /** Whether this step needs a captcha now: sign-up and forgot password always, sign-in after failures. */
    public function required(string $step, ?string $email, ?string $ip): bool
    {
        if ($this->provider() === null) {
            return false;
        }

        return $step !== 'sign_in' || max($this->failures('email', (string) $email), $this->failures('ip', (string) $ip)) >= (int) $this->settings->get('captcha.sign_in_after');
    }

    /** Refuses the attempt (field `captcha`) unless the token checks out. */
    public function check(string $step, ?string $token, ?string $email, ?string $ip): void
    {
        if (! $this->required($step, $email, $ip)) {
            return;
        }
        if ($token === null || $token === '') {
            throw ValidationException::withMessages(['captcha' => 'Please confirm you are not a robot.']);
        }
        if (! $this->verify($token, $ip)) {
            throw ValidationException::withMessages(['captcha' => 'The robot check didn\'t pass. Please try it again.']);
        }
    }

    public function verify(string $token, ?string $ip): bool
    {
        $provider = $this->provider();
        if ($provider === null) {
            return true;
        }
        try {
            $answer = Http::asForm()->timeout(5)->post(self::VERIFY[$provider], array_filter(['secret' => $this->secret($provider), 'response' => $token, 'remoteip' => $ip,
                'sitekey' => $provider === 'hcaptcha' ? $this->siteKey($provider) : null]))->throw()->json();
        } catch (Throwable) {
            return $this->settings->get('captcha.fail_open') === true;   // the provider can't be reached
        }
        if (! is_array($answer) || ($answer['success'] ?? false) !== true) {
            return false;
        }

        return $provider !== 'recaptcha_v3' || (float) ($answer['score'] ?? 0) >= (float) $this->settings->get('captcha.recaptcha_v3.min_score');
    }

    /**
     * Checks a provider's secret with the provider (a made-up token: a wrong secret and a wrong token are told apart).
     *
     * @return array{ok: bool, message: string}
     */
    public static function testSecret(string $provider, string $secret): array
    {
        try {
            $answer = Http::asForm()->timeout(8)->post(self::VERIFY[$provider], ['secret' => $secret, 'response' => 'test-token'])->json();
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'The provider could not be reached: '.mb_substr($e->getMessage(), 0, 200)];
        }
        $codes = is_array($answer) && is_array($answer['error-codes'] ?? null) ? array_map('strval', $answer['error-codes']) : [];
        $badSecret = array_intersect($codes, ['invalid-input-secret', 'missing-input-secret', 'invalid-or-already-seen-response-secret', 'sitekey-secret-mismatch']) !== [];

        return $badSecret ? ['ok' => false, 'message' => 'The provider refused the secret key ('.implode(', ', $codes).'). Copy it again from the provider.']
            : ['ok' => true, 'message' => 'The provider accepted the secret key.'];
    }

    public function failed(?string $email, ?string $ip): void
    {
        foreach (['email' => (string) $email, 'ip' => (string) $ip] as $kind => $value) {
            if ($value !== '') {
                $key = $this->key($kind, $value);
                Cache::add($key, 0, now()->addMinutes(30));
                Cache::increment($key);
            }
        }
    }

    public function succeeded(?string $email, ?string $ip): void
    {
        Cache::forget($this->key('email', (string) $email));
        Cache::forget($this->key('ip', (string) $ip));
    }

    private function failures(string $kind, string $value): int
    {
        return $value === '' ? 0 : (int) Cache::get($this->key($kind, $value), 0);
    }

    private function key(string $kind, string $value): string
    {
        return 'captcha.failures.'.$kind.'.'.hash('sha256', mb_strtolower($value));
    }

    private function siteKey(string $provider): string
    {
        return (string) $this->settings->get("captcha.{$provider}.site_key");
    }

    private function secret(string $provider): string
    {
        return (string) $this->settings->get("captcha.{$provider}.secret");
    }
}
