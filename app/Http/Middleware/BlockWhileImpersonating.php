<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Modules\Organizations\Application\Impersonation;
use Symfony\Component\HttpFoundation\Response;

/**
 * While staff are signed in as a customer (Impersonation), what only the person may do is refused: their sign-in and
 * security (password, two-factor, passkeys, email, sessions, API keys), money (payments, saved cards, top-ups, coupons,
 * billing setup and model, tax certificates), people (members, invitations, ownership), legal acceptance, closing the
 * organization, and machine passwords. Looking around and helping with resources stays possible.
 */
final class BlockWhileImpersonating
{
    private const array REFUSED = [
        'api.v1.me.update', 'api.v1.me.destroy', 'api.v1.me.avatar.*', 'api.v1.me.sessions.destroy', 'api.v1.api-tokens.*',
        'api.v1.billing.*', 'api.v1.payment-methods.*', 'api.v1.invoices.payment-link', 'api.v1.invoices.tax-withholdings.*', 'api.v1.debit-notes.payment-link',
        'api.v1.tax-withholdings.*', 'api.v1.members.*', 'api.v1.invitations.*', 'api.v1.organizations.transfer-ownership', 'api.v1.closure.*',
        'api.v1.legal.accept', 'api.v1.virtual-machines.reset-password',
        'password.*', 'user-password.update', 'user-profile-information.update', 'two-factor.*', 'passkey.*', 'verification.send',
    ];

    public function __construct(private Impersonation $impersonation) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() || $this->impersonation->current($request) === null) {
            return $next($request);
        }
        $name = (string) $request->route()?->getName();
        if ($name === 'logout') {
            $this->impersonation->end($request);

            return new JsonResponse(null, 204);
        }
        if (Str::is(self::REFUSED, $name)) {
            return new JsonResponse(['message' => 'Not available while our staff are signed in as this customer. Only the customer can do this.', 'code' => 'staff_session'], 403);
        }

        return $next($request);
    }
}
