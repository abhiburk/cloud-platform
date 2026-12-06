<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use DateTimeInterface;
use Illuminate\Support\Facades\Cache;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\CloudBill\CloudBillException;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Application\CatalogPublisher;

/**
 * Tells CloudBill what the organization runs (integration contract §2–4). A resource is registered when it exists and
 * terminated when it is gone; CloudBill prices it (its offering, the customer's price book) on the organization's
 * auto-attach subscription and follows its lifecycle. Every call carries a deterministic `event_id`, so a retry after
 * a timeout or a crash can never bill twice.
 */
final readonly class BillableResources
{
    /**
     * Resource types the platform reports, and the CloudBill catalog service each maps to: the platform's own services
     * (CloudBill ADR-0064), where its published offerings are; a resource's offering is matched within that service.
     */
    public const array TYPES = [
        'compute.instance' => ['Virtual machine', 'cloud.compute'],
        'compute.memory' => ['Machine memory (custom plans)', 'cloud.compute'],
        'network.ip_address' => ['Public IP address', 'cloud.networking'],
        'license.os' => ['Operating system licence', 'cloud.licences'],
        'storage.volume' => ['Block storage volume', 'cloud.storage'],
        'network.network' => ['Guest network', 'cloud.networking'],
        'network.vpc' => ['VPC', 'cloud.networking'],
        'network.vpc_tier' => ['VPC tier', 'cloud.networking'],
        'storage.snapshot' => ['Volume snapshot', 'cloud.storage'],
        'storage.backup' => ['Machine backup', 'cloud.storage'],
        'storage.image' => ['Template or ISO', 'cloud.storage'],
        'network.bandwidth' => ['Machine bandwidth', 'cloud.networking'],
        'network.vpn_connection' => ['Site-to-site VPN connection', 'cloud.networking'],
        'network.load_balancer' => ['Load balancer', 'cloud.networking'],
        'network.remote_access_vpn' => ['Remote access VPN', 'cloud.networking'],
        'service.addon' => ['Machine add-on', 'cloud.addons'],
        'service.account' => ['Account service', 'cloud.addons'],
        'kubernetes.cluster' => ['Kubernetes cluster', 'cloud.containers'],
        'storage.bucket' => ['Object storage bucket', 'cloud.storage'],
    ];

    public function __construct(private CloudBillClient $cloudBill) {}

    /**
     * Declares the resource types, the platform's services and meters (CatalogPublisher) and maps each type to its
     * service, moving a mapping that points elsewhere (idempotent; once per deploy, then cached).
     */
    public function setUp(): void
    {
        app(CatalogPublisher::class)->ensureServicesAndMeters();
        $mapped = [];
        foreach ($this->cloudBill->get('catalog/mappings', ['limit' => 200])['data'] ?? [] as $m) {
            if (is_array($m) && ($m['external_offering_reference'] ?? null) === null && is_string($m['external_resource_type'] ?? null)) {
                $mapped[$m['external_resource_type']] = $m;
            }
        }
        foreach (self::TYPES as $code => [, $service]) {
            $current = $mapped[$code] ?? null;
            if ($current === null) {
                // Keyed per set of types: CloudBill keeps a refused request's answer under its key (ADR-0011), so a mapping
                // refused once (its type not declared yet) is asked again, with a new key, when the types change.
                $this->cloudBill->post('catalog/mappings', ['external_resource_type' => $code, 'service' => $service], "mapping-{$code}-{$service}-".self::setUpKey());
            } elseif (($current['service'] ?? null) !== $service) {
                $this->cloudBill->patch("catalog/mappings/{$current['id']}", ['service' => $service]);
            }
        }
        Cache::forever(self::setUpKey(), true);
    }

    /** Done once per set of resource types: a type added in a release declares itself on the next call. */
    private static function setUpKey(): string
    {
        return 'cloudbill.resource-setup.'.hash('crc32b', (string) json_encode(self::TYPES));
    }

    /**
     * @param  array<string, string>  $metadata
     * @param  string|null  $commitment  a commitment definition for a yearly price ("Yearly, paid monthly", Commitments)
     */
    public function register(BillingProfile $profile, string $type, string $id, string $offering, string $displayName, DateTimeInterface $startedAt, array $metadata = [], ?string $billingCycle = null, string $quantity = '1', ?string $commitment = null): void
    {
        if (! Cache::get(self::setUpKey())) {
            $this->setUp();
        }
        $this->subscription($profile);
        $this->call(fn () => $this->cloudBill->post('resources', [
            'event_id' => "registered:{$type}:{$id}", 'external_resource_type' => $type, 'external_resource_id' => $id,
            'customer_reference' => $profile->organization_id, 'offering_reference' => $offering, 'display_name' => $displayName,
            'quantity' => $quantity, 'metadata' => $metadata, 'started_at' => $startedAt->format(DATE_RFC3339_EXTENDED),
            ...($billingCycle === null ? [] : ['billing_cycle' => $billingCycle]), ...($commitment === null ? [] : ['commitment' => $commitment]),
        ], "registered:{$type}:{$id}"), 'resource_already_registered');
    }

    public function terminate(string $type, string $id, DateTimeInterface $at): void
    {
        $this->call(fn () => $this->cloudBill->post('resource-events', [
            'event_id' => "terminated:{$type}:{$id}", 'type' => 'terminated', 'external_resource_type' => $type, 'external_resource_id' => $id,
            'occurred_at' => $at->format(DATE_RFC3339_EXTENDED),
        ], "terminated:{$type}:{$id}"), 'invalid_resource_event');
    }

    /**
     * Bills a resource differently from `$at` on: another offering (hourly ↔ fixed term) and/or another billing cycle
     * (ADR-0049 §6 in CloudBill). The event id names the change, so a retry replays instead of switching twice.
     * `$commitment`: null leaves it as it is, '' ends paying monthly, a code starts it (ADR-0059 in CloudBill).
     */
    public function change(string $type, string $id, string $eventId, DateTimeInterface $at, ?string $offering, ?string $billingCycle, ?string $quantity = null, ?string $commitment = null): void
    {
        $changes = array_filter(['offering_reference' => $offering, 'quantity' => $quantity], static fn (?string $v): bool => $v !== null);
        $this->cloudBill->post('resource-events', [...array_filter([
            'event_id' => $eventId, 'type' => 'updated', 'external_resource_type' => $type, 'external_resource_id' => $id,
            'occurred_at' => $at->format(DATE_RFC3339_EXTENDED), 'changes' => $changes === [] ? null : $changes,
            'billing_cycle' => $billingCycle,
        ], static fn (mixed $v): bool => $v !== null), ...($commitment === null ? [] : ['commitment' => $commitment === '' ? null : $commitment])], $eventId);
    }

    /**
     * A one-time charge on the organization's subscription (ADR-0061 in CloudBill): priced from its one_time price,
     * on the next invoice, from a prepaid wallet at the next charge cycle. `$reference` (the order) makes it
     * idempotent: the same reference returns the charge already made.
     *
     * @return string CloudBill's charge id
     */
    public function charge(BillingProfile $profile, string $offering, int $quantity, string $description, string $reference): string
    {
        $subscription = $this->subscription($profile);

        return (string) $this->cloudBill->post("subscriptions/{$subscription}/charges", ['offering' => $offering, 'quantity' => (string) $quantity,
            'description' => $description, 'external_reference' => $reference], "charge:{$reference}")['data']['id'];
    }

    /** The organization's subscription resources attach to, created once (same idempotency key every time). */
    private function subscription(BillingProfile $profile): string
    {
        if ($profile->cloudbill_subscription_id !== null) {
            return $profile->cloudbill_subscription_id;
        }
        $created = $this->cloudBill->post('subscriptions', [
            'billing_account_id' => $profile->cloudbill_billing_account_id, 'auto_attach_resources' => true, 'items' => [],
            'external_id' => $profile->organization_id,
        ], 'subscription-'.$profile->id);
        $id = (string) $created['data']['id'];
        $profile->forceFill(['cloudbill_subscription_id' => $id])->save();

        return $id;
    }

    /**
     * A replay (same event id) is fine; so is CloudBill saying the change already happened (registered already, or
     * terminated already), which happens when an earlier attempt succeeded but its answer was lost.
     *
     * @param  callable(): array<string, mixed>  $call
     */
    /**
     * A measured quantity of a meter on a resource (CloudBill usage event). The event id is deterministic, so a retry is
     * a duplicate, never a second charge.
     */
    public function usage(string $eventId, string $meter, string $quantity, DateTimeInterface $at, string $type, string $id): void
    {
        $this->cloudBill->post('usage-events', ['event_id' => $eventId, 'meter' => $meter, 'quantity' => $quantity, 'occurred_at' => $at->format(DATE_RFC3339_EXTENDED),
            'resource' => ['type' => $type, 'external_id' => $id]], $eventId);
    }

    private function call(callable $call, string $alreadyDone): void
    {
        try {
            $call();
        } catch (CloudBillException $exception) {
            if ($exception->errorCode !== $alreadyDone) {
                throw $exception;
            }
        }
    }
}
