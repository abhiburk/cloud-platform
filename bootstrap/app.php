<?php

use App\Http\Middleware\BlockWhileImpersonating;
use App\Http\Middleware\RestrictApiTokens;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Modules\Billing\CloudBill\CloudBillException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The single-page app on the same domain authenticates with Sanctum's session cookie.
        $middleware->statefulApi();
        // API tokens: only their organization's resources and billing, at most 120 requests a minute per token.
        $middleware->api(append: [RestrictApiTokens::class, 'throttle:api-tokens']);
        // Staff signed in as a customer: what only the customer may do is refused (sign-in, security, money, people).
        $middleware->api(append: [BlockWhileImpersonating::class]);
        $middleware->web(append: [BlockWhileImpersonating::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // CloudBill unreachable (or refusing something the platform did not expect): a clear answer instead of a 500.
        // Nothing was changed by the failed call; the customer can try again.
        $exceptions->render(function (CloudBillException $e, Request $request) {
            if (! ($request->is('api/*') || $request->expectsJson())) {
                return null;
            }
            report($e);

            return $e->isTransient()
                ? response()->json(['message' => 'Billing is temporarily unavailable. Please try again in a minute.', 'code' => 'billing_unavailable'], 503, ['Retry-After' => (string) ($e->retryAfterSeconds ?? 30)])
                : response()->json(['message' => 'Billing could not complete this request. Please try again, or contact support if it keeps happening.', 'code' => 'billing_error'], 502);
        });
    })->create();
