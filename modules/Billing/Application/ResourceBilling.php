<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Modules\Billing\CloudBill\CloudBillException;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\BillingCycle;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Changing how a single-part resource (a volume, a network) is billed: now (CloudBill prorates and credits unused
 * prepaid time), or at the end of its term so the term is used in full and the next one never charged. A year paid
 * monthly is left only when it ends. A resource CloudBill doesn't bill yet just takes the new choice.
 *
 * The model carries: organization_id, billed_at, billing_ended_at, billing_cycle, paid_monthly, price_reference,
 * billing_version, billing_switch_to, billing_switch_paid_monthly, billing_switch_at.
 */
final readonly class ResourceBilling
{
    /** A switch at the end of a term is made this long before it renews, so the next term is never charged. */
    public const int LEAD_MINUTES = 15;

    public function __construct(private BillableResources $billing, private Commitments $commitments, private Ordering $ordering) {}

    /**
     * @param  string  $type  CloudBill resource type (storage.volume, network.network)
     * @param  string  $key  the portal's terms key ("volume:{id}")
     */
    public function change(Model $resource, string $type, string $key, PriceReference $to, BillingCycle $cycle, bool $paidMonthly, bool $termEnd = false): void
    {
        $paidMonthly = Commitments::paidMonthly($cycle, $paidMonthly);
        if ($resource->getAttribute('billing_cycle') === $cycle->value && (bool) $resource->getAttribute('paid_monthly') === $paidMonthly) {
            return;
        }
        $profile = BillingProfile::query()->where('organization_id', $resource->getAttribute('organization_id'))->firstOrFail();
        if ($resource->getAttribute('paid_monthly') && ! $termEnd && ($until = $this->committedUntil($profile, $key)) !== null) {
            throw new ConflictHttpException("It is paid monthly over its term, until {$until->toFormattedDayDateString()}: change its billing when that term ends.");
        }
        if (! $termEnd) {
            $paidMonthly ? $this->ordering->checkPaidMonthly($profile, [$to]) : $this->ordering->check($profile, [$to], $cycle->isHourly() ? null : $cycle->unit());
        }
        /** @var array{offering: string, billing_cycle: string|null} $old */
        $old = $resource->getAttribute('price_reference');
        $version = (int) $resource->getAttribute('billing_version') + 1;
        $billed = $resource->getAttribute('billed_at') !== null && $resource->getAttribute('billing_ended_at') === null;
        if ($billed) {
            $wasCommitted = $this->commitments->forReference((bool) $resource->getAttribute('paid_monthly'), $old) !== null;
            $committed = $this->commitments->forReference($paidMonthly, $to->toArray());
            $cycleChanged = $to->billingCycle !== ($old['billing_cycle'] ?? null);
            try {
                $this->billing->change($type, (string) $resource->getKey(), "billing:{$type}:{$resource->getKey()}:{$version}", now(),
                    $to->offering !== $old['offering'] ? $to->offering : null, PriceReference::cycleOf($to->toArray()), null,
                    $wasCommitted === ($committed !== null) && ($committed === null || ! $cycleChanged) ? null : ($committed ?? ''));
            } catch (CloudBillException $exception) {
                if ($exception->isTransient()) {
                    throw $exception;
                }
                throw ValidationException::withMessages(['billing_cycle' => 'This billing option can\'t be used for it right now.']);
            }
        }
        $resource->forceFill(['billing_cycle' => $cycle->value, 'paid_monthly' => $paidMonthly, 'price_reference' => $to->toArray(), 'billing_version' => $version,
            'billing_switch_to' => null, 'billing_switch_paid_monthly' => false, 'billing_switch_at' => null])->save();
    }

    /** Schedules a change for the end of the current term (or year paid monthly). */
    public function schedule(Model $resource, string $key, BillingCycle $cycle, bool $paidMonthly): void
    {
        $paidMonthly = Commitments::paidMonthly($cycle, $paidMonthly);
        if ($resource->getAttribute('billing_cycle') === BillingCycle::HOURLY) {
            throw ValidationException::withMessages(['timing' => 'It is billed hourly: there is no term to wait for.']);
        }
        if ($resource->getAttribute('billing_cycle') === $cycle->value && (bool) $resource->getAttribute('paid_monthly') === $paidMonthly) {
            $this->cancel($resource);

            return;
        }
        $profile = BillingProfile::query()->where('organization_id', $resource->getAttribute('organization_id'))->firstOrFail();
        $term = collect(app(Terms::class)->of($profile))->firstWhere('key', $key);
        $end = is_array($term) ? ($term['commitment']['term']['end'] ?? $term['renews_at'] ?? null) : null;
        if (! is_string($end)) {
            throw new ConflictHttpException('CloudBill has no term to renew for it. Change billing now instead.');
        }
        $at = CarbonImmutable::parse($end)->subMinutes(self::LEAD_MINUTES);
        $resource->forceFill(['billing_switch_to' => $cycle->value, 'billing_switch_paid_monthly' => $paidMonthly, 'billing_switch_at' => $at->isPast() ? now() : $at])->save();
    }

    public function cancel(Model $resource): void
    {
        $resource->forceFill(['billing_switch_to' => null, 'billing_switch_paid_monthly' => false, 'billing_switch_at' => null])->save();
    }

    private function committedUntil(BillingProfile $profile, string $key): ?CarbonImmutable
    {
        $term = collect(app(Terms::class)->of($profile))->firstWhere('key', $key);
        $end = is_array($term) ? ($term['commitment']['term']['end'] ?? null) : null;

        return is_string($end) ? CarbonImmutable::parse($end) : null;
    }
}
