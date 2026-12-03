<?php

declare(strict_types=1);

namespace Modules\Marketplace\Application;

use App\Models\User;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\BillableResources;
use Modules\Billing\Application\Ordering;
use Modules\Billing\Application\PriceReference;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\Extra;
use Modules\Marketplace\Domain\ServiceOrder;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Organization;
use Throwable;

/**
 * One-time services (docs/ADDONS.md §3): a setup, a migration, hours of help. The customer orders; staff do the work
 * and mark it done, which charges it once in CloudBill (a one-time charge on the organization's subscription,
 * idempotent by the order's id). Cancelled orders are never charged. A charge CloudBill missed is retried by
 * platform:services:sync with the same reference, so it is never made twice.
 */
final readonly class OneTimeServices
{
    public function __construct(private BillableResources $billing, private Ordering $ordering, private Notifier $notifier) {}

    /** Orders it; a prepaid wallet must cover it now, as it is charged once the work is done. */
    public function order(Organization $organization, string $code, int $quantity, ?string $details, User $user): ServiceOrder
    {
        $extra = Extra::query()->where('kind', Extra::ONE_TIME)->where('is_enabled', true)->where('code', $code)->first()
            ?? throw ValidationException::withMessages(['code' => 'Choose one of the services on offer.']);
        $reference = $extra->priceReference()?->times($quantity) ?? throw ValidationException::withMessages(['code' => "{$extra->name} has no price yet."]);
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->firstOrFail();
        $total = $this->ordering->total($profile, [$reference]);
        if ($profile->payment_model === 'prepaid' && ! $this->ordering->covers($profile, $total)) {
            throw ValidationException::withMessages(['quantity' => "This costs {$total['currency']} {$total['amount']} plus tax, charged once the work is done. Add funds to your wallet first."]);
        }

        return ServiceOrder::query()->create(['organization_id' => $organization->id, 'extra_id' => $extra->id, 'name' => $extra->name, 'quantity' => $quantity,
            'details' => $details, 'status' => 'requested', 'price_reference' => $reference->toArray(), 'requested_by' => $user->id]);
    }

    /** The customer changed their mind before the work was done: never charged. */
    public function cancel(ServiceOrder $order): ServiceOrder
    {
        if ($order->status !== 'requested') {
            throw ValidationException::withMessages(['order' => 'Only an order we haven\'t done yet can be cancelled.']);
        }
        $order->forceFill(['status' => 'cancelled', 'cancelled_at' => now()])->save();

        return $order;
    }

    /** Staff did the work: it is charged now, and the customer hears about it. */
    public function done(ServiceOrder $order, string $staffName, ?string $note): ServiceOrder
    {
        if ($order->status !== 'requested') {
            throw ValidationException::withMessages(['note' => 'This order is not waiting for us.']);
        }
        $order->forceFill(['status' => 'done', 'done_at' => now(), 'done_by' => $staffName, 'note' => $note])->save();
        $this->sync($order);
        $this->tell($order, "{$order->name} is done", $note ?? "We've finished {$order->name} for you.", 'success');

        return $order;
    }

    /** Staff can't do it: cancelled (never charged), and the customer hears why. */
    public function decline(ServiceOrder $order, string $staffName, string $reason): ServiceOrder
    {
        if ($order->status !== 'requested') {
            throw ValidationException::withMessages(['note' => 'This order is not waiting for us.']);
        }
        $order->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'done_by' => $staffName, 'note' => $reason])->save();
        $this->tell($order, "We can't do {$order->name}", $reason, 'warning');

        return $order;
    }

    /** Charges a done order CloudBill hasn't charged yet (same reference every time). */
    public function sync(ServiceOrder $order): void
    {
        if ($order->status !== 'done' || $order->charged_at !== null) {
            return;
        }
        try {
            $profile = BillingProfile::query()->where('organization_id', $order->organization_id)->firstOrFail();
            $reference = PriceReference::fromArray($order->price_reference) ?? throw new \LogicException('An order without a price.');
            $id = $this->billing->charge($profile, $reference->offering, $order->quantity, $order->quantity > 1 ? "{$order->name} × {$order->quantity}" : $order->name, "service-order:{$order->id}");
            $order->forceFill(['charged_at' => now(), 'cloudbill_charge_id' => $id])->save();
        } catch (Throwable $exception) {
            report($exception);   // platform:services:sync tries again
        }
    }

    /** @return array<string, mixed> */
    public static function json(ServiceOrder $order): array
    {
        $order->loadMissing('extra');

        return ['id' => $order->id, 'code' => $order->extra->code, 'name' => $order->name, 'quantity' => $order->quantity, 'details' => $order->details, 'status' => $order->status,
            'note' => $order->note, 'done_at' => $order->done_at?->toIso8601ZuluString(), 'cancelled_at' => $order->cancelled_at?->toIso8601ZuluString(),
            'created_at' => $order->created_at->toIso8601ZuluString()];
    }

    /** @param  'success'|'warning'  $level */
    private function tell(ServiceOrder $order, string $title, string $body, string $level): void
    {
        $message = new PortalMessage(Category::Billing, $title, $body, '/marketplace?tab=services', $level, $order->organization_id, template: 'order.one_time');
        $requester = $order->requested_by === null ? null : User::query()->whereKey($order->requested_by)->first();
        $requester !== null ? $this->notifier->toUser($requester, $message) : $this->notifier->toMembers(Organization::query()->findOrFail($order->organization_id), $message);
    }
}
