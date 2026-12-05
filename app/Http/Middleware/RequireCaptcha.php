<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Site\Application\Captcha;
use Symfony\Component\HttpFoundation\Response;

/**
 * The robot check on the sign-in screens (docs/PLATFORM_SETTINGS_PLAN.md §6): sign-up and forgot password always,
 * sign-in after failed attempts (Settings → Captcha). The token comes as `captcha_token`; a refusal is a 422 on
 * `captcha`, which the screens answer by showing the check.
 */
final class RequireCaptcha
{
    private const array STEPS = ['register.store' => 'sign_up', 'password.email' => 'forgot_password', 'login.store' => 'sign_in'];

    public function __construct(private readonly Captcha $captcha) {}

    public function handle(Request $request, Closure $next): Response
    {
        $step = self::STEPS[(string) $request->route()?->getName()] ?? null;
        if ($step !== null && $request->isMethod('POST')) {
            $this->captcha->check($step, $request->string('captcha_token')->toString(), mb_strtolower($request->string('email')->trim()->toString()), $request->ip());
        }

        return $next($request);
    }
}
