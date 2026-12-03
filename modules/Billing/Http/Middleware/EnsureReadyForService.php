<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Modules\Billing\Application\Readiness;
use Modules\Billing\Domain\BillingProfile;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * The ready-for-service gate (design pack §4): anything that creates a billable resource runs only while CloudBill says
 * the organization's billing account is ready. Used as `billing.ready` on routes with an {organization} parameter.
 *
 * Not ready locally: CloudBill is asked once (a webhook may still be on its way). CloudBill unreachable: refused,
 * since starting a resource nobody can bill for is the worse mistake.
 */
final readonly class EnsureReadyForService
{
    public function __construct(private Readiness $readiness) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Runs before or after route model binding, so accept the model or its id.
        $organization = $request->route('organization');
        if (! $organization instanceof Organization) {
            $organization = is_string($organization) && Str::isUuid($organization) ? Organization::query()->find($organization) : null;
        }
        if ($organization === null) {
            throw new NotFoundHttpException;
        }
        Membership::of($request, $organization);
        if ($organization->isClosing()) {
            return new JsonResponse(['message' => 'This organization is being closed. Its owner can cancel that to create resources again.', 'code' => 'organization_closing'], 409);
        }

        $profile = BillingProfile::for($organization);
        if ($profile->suspended_at !== null || $profile->restricted_at !== null) {
            $suspended = $profile->suspended_at !== null;

            return new JsonResponse([
                'message' => ($suspended ? 'Your account is suspended' : 'Your account is restricted').' because '.self::because($profile->enforcement_reason)
                    .', so nothing new can be created or started. It is lifted on its own once that is settled.',
                'code' => $suspended ? 'account_suspended' : 'account_restricted',
                'reason' => $profile->enforcement_reason,
            ], 409);
        }
        if (! $profile->ready_for_service && $profile->isSetUp()) {
            try {
                $profile = $this->readiness->refresh($profile);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        if ($profile->ready_for_service) {
            return $next($request);
        }

        return new JsonResponse([
            'message' => $profile->hasOnboarded()
                ? ($profile->readiness_reason === 'awaiting_top_up'
                    ? 'Your wallet is below the minimum balance. Add funds (Billing → Add funds) to create resources.'
                    : 'Your billing account is on hold, so nothing new can be created right now.')
                : ($profile->isSetUp() ? 'Your billing account is not ready yet. Finish setting up billing to create resources.'
                : 'Set up billing before creating resources.'),
            'code' => 'billing_not_ready',
            'reason' => $profile->readiness_reason,
        ], 409);
    }

    /** CloudBill's trigger, said for the customer. */
    public static function because(?string $reason): string
    {
        return match ($reason) {
            'invoice_overdue' => 'an invoice is overdue: pay it',
            'wallet_negative_balance' => 'your wallet is below zero: add funds',
            'wallet_low_balance' => 'your wallet is low: add funds',
            'credit_limit_exceeded' => 'what you owe is over your credit limit: pay what is due',
            default => 'of an unpaid balance: pay what is due',
        };
    }
}
