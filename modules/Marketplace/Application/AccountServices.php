<?php

declare(strict_types=1);

namespace Modules\Marketplace\Application;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\BillableResources;
use Modules\Billing\Application\Ordering;
use Modules\Billing\Application\PriceReference;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\BillingCycle;
use Modules\Catalog\Domain\Extra;
use Modules\Marketplace\Domain\ServiceSubscription;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Organization;
use Throwable;

/**
 * Account services (docs/ADDONS.md §2): sold to the organization, not to a machine (support plans, managed services),
 * monthly or yearly at a CloudBill price. Each is its own CloudBill resource (`service.account`) on the organization's
 * subscription, registered from when it works (staff may set it up first) and terminated when it is cancelled.
 * Services in one group replace each other: choosing another support plan ends the current one now (prorated).
 * CloudBill calls are retried by platform:services:sync; their event ids make retries safe.
 */
final readonly class AccountServices
{
    public const string TYPE = 'service.account';

    public function __construct(private BillableResources $billing, private Ordering $ordering, private Notifier $notifier) {}

    /** Subscribes the organization; a prepaid wallet must cover the first period, charged upfront. */
    public function subscribe(Organization $organization, string $code, string $cycle, User $user): ServiceSubscription
    {
        $extra = Extra::query()->where('kind', Extra::SERVICE)->where('is_enabled', true)->where('code', $code)->first()
            ?? throw ValidationException::withMessages(['code' => 'Choose one of the services on offer.']);
        $billingCycle = BillingCycle::tryFrom($cycle);
        if ($billingCycle === null || $billingCycle->isHourly()) {
            throw ValidationException::withMessages(['billing_cycle' => 'Choose how often it is billed: monthly, yearly or another period on offer.']);
        }
        if (ServiceSubscription::query()->where('organization_id', $organization->id)->where('extra_id', $extra->id)->whereIn('status', ['pending', 'active'])->exists()) {
            throw ValidationException::withMessages(['code' => "You already have {$extra->name}."]);
        }
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->firstOrFail();
        $reference = self::reference($extra, $billingCycle);
        if ($reference === null || $this->ordering->first($profile, [$reference]) === null) {
            throw ValidationException::withMessages(['billing_cycle' => "{$extra->name} isn't offered {$billingCycle->label()} for your account."]);
        }
        // Charged in advance: a prepaid wallet must cover the first period.
        $total = $this->ordering->total($profile, [$reference]);
        if ($profile->payment_model === 'prepaid' && ! $this->ordering->covers($profile, $total)) {
            throw ValidationException::withMessages(['billing_cycle' => "The first {$billingCycle->unit()} is charged in advance: {$total['currency']} {$total['amount']} plus tax. Add funds to your wallet first."]);
        }

        [$subscription, $replaced] = DB::transaction(function () use ($organization, $extra, $billingCycle, $reference, $user): array {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();
            $live = ServiceSubscription::query()->where('organization_id', $organization->id)->whereIn('status', ['pending', 'active']);
            if ((clone $live)->where('extra_id', $extra->id)->exists()) {
                throw ValidationException::withMessages(['code' => "You already have {$extra->name}."]);
            }
            // Another plan of the same group ends now: CloudBill credits its unused time.
            $replaced = $extra->service_group === null ? null : (clone $live)->where('service_group', $extra->service_group)->first();
            if ($replaced !== null) {
                $this->end($replaced);
            }
            $automatic = $extra->delivery === 'automatic';
            $subscription = ServiceSubscription::query()->create(['organization_id' => $organization->id, 'extra_id' => $extra->id, 'name' => $extra->name,
                'service_group' => $extra->service_group, 'status' => $automatic ? 'active' : 'pending', 'billing_cycle' => $billingCycle->value,
                'price_reference' => $reference->toArray(), 'requested_by' => $user->id, 'delivered_at' => $automatic ? now() : null]);

            return [$subscription, $replaced];
        });
        if ($replaced !== null) {
            $this->sync($replaced);
        }
        $this->sync($subscription);

        return $subscription;
    }

    /** Ends a service now (one not set up yet is cancelled and never billed). */
    public function cancel(ServiceSubscription $subscription): ServiceSubscription
    {
        if (in_array($subscription->status, ['pending', 'active'], true)) {
            $this->end($subscription);
            $this->sync($subscription);
        }

        return $subscription;
    }

    /** Staff set it up: billed from now, and the customer hears about it. */
    public function deliver(ServiceSubscription $subscription, string $staffName, ?string $note): ServiceSubscription
    {
        if ($subscription->status !== 'pending') {
            throw ValidationException::withMessages(['note' => 'This service is not waiting to be set up.']);
        }
        $subscription->forceFill(['status' => 'active', 'delivered_at' => now(), 'delivered_by' => $staffName, 'note' => $note])->save();
        $this->sync($subscription);
        $this->tell($subscription, "{$subscription->name} is ready", $note ?? "{$subscription->name} is set up for your organization.", 'success');

        return $subscription;
    }

    /** Staff can't set it up: cancelled (never billed), and the customer hears why. */
    public function decline(ServiceSubscription $subscription, string $staffName, string $reason): ServiceSubscription
    {
        if ($subscription->status !== 'pending') {
            throw ValidationException::withMessages(['note' => 'This service is not waiting to be set up.']);
        }
        $subscription->forceFill(['status' => 'cancelled', 'ended_at' => now(), 'delivered_by' => $staffName, 'note' => $reason])->save();
        $this->tell($subscription, "{$subscription->name} couldn't be set up", $reason, 'warning');

        return $subscription;
    }

    /** The organization is closing or terminated: every service ends now. */
    public function endAll(string $organizationId): void
    {
        foreach (ServiceSubscription::query()->where('organization_id', $organizationId)->whereIn('status', ['pending', 'active'])->get() as $subscription) {
            $this->cancel($subscription);
        }
    }

    /**
     * Those with a CloudBill call still open.
     *
     * @param  Builder<ServiceSubscription>  $query
     * @return Builder<ServiceSubscription>
     */
    public static function open(Builder $query): Builder
    {
        return $query->where(static fn (Builder $q): Builder => $q->where('status', 'active')->whereNull('billed_at'))
            ->orWhere(static fn (Builder $q): Builder => $q->where('status', 'ended')->whereNotNull('billed_at')->whereNull('billing_ended_at'));
    }

    /** Tells CloudBill what changed; safe to call at any time (failures are retried by the sync). */
    public function sync(ServiceSubscription $subscription): void
    {
        try {
            if ($subscription->billed_at === null && in_array($subscription->status, ['active', 'ended'], true) && $subscription->delivered_at !== null) {
                $profile = BillingProfile::query()->where('organization_id', $subscription->organization_id)->firstOrFail();
                $reference = PriceReference::fromArray($subscription->price_reference) ?? throw new \LogicException('A service without a price.');
                $this->billing->register($profile, self::TYPE, $subscription->id, $reference->offering, $subscription->name, $subscription->delivered_at,
                    ['service' => $subscription->loadMissing('extra')->extra->code], $reference->billingCycle);
                $subscription->forceFill(['billed_at' => now()])->save();
            }
            if ($subscription->status === 'ended' && $subscription->billed_at !== null && $subscription->billing_ended_at === null) {
                $this->billing->terminate(self::TYPE, $subscription->id, $subscription->ended_at ?? now());
                $subscription->forceFill(['billing_ended_at' => now()])->save();
            }
        } catch (Throwable $exception) {
            report($exception);   // platform:services:sync tries again
        }
    }

    /** The service's fixed-term price at this cycle (its offering, recurring), if staff linked one. */
    public static function reference(Extra $extra, BillingCycle $cycle): ?PriceReference
    {
        foreach ($extra->candidates($cycle, 1) as $candidate) {
            if ($candidate->chargeType === 'recurring' && $candidate->billingCycle === $cycle->cloudBillCycle()) {
                return $candidate;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public static function json(ServiceSubscription $subscription): array
    {
        $subscription->loadMissing('extra');

        return ['id' => $subscription->id, 'code' => $subscription->extra->code, 'name' => $subscription->name, 'group' => $subscription->service_group, 'status' => $subscription->status,
            'billing_cycle' => $subscription->billing_cycle, 'note' => $subscription->note, 'delivered_at' => $subscription->delivered_at?->toIso8601ZuluString(),
            'ended_at' => $subscription->ended_at?->toIso8601ZuluString(), 'created_at' => $subscription->created_at->toIso8601ZuluString()];
    }

    private function end(ServiceSubscription $subscription): void
    {
        $subscription->forceFill(['status' => $subscription->status === 'active' ? 'ended' : 'cancelled', 'ended_at' => now()])->save();
    }

    /** @param  'success'|'warning'  $level */
    private function tell(ServiceSubscription $subscription, string $title, string $body, string $level): void
    {
        $message = new PortalMessage(Category::Billing, $title, $body, '/marketplace?tab=services', $level, $subscription->organization_id, template: 'order.account_service');
        $requester = $subscription->requested_by === null ? null : User::query()->whereKey($subscription->requested_by)->first();
        $requester !== null ? $this->notifier->toUser($requester, $message) : $this->notifier->toMembers(Organization::query()->findOrFail($subscription->organization_id), $message);
    }
}
