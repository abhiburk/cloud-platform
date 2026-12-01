<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Illuminate\Contracts\Cache\Repository as Cache;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;

/**
 * What the organization has run up since its last invoice, before tax, per resource as the portal knows them: a machine
 * with its public IPv4 and licence, a volume, a network. CloudBill's estimate (the invoice is the final word), read
 * through one call and kept for a minute, since every resource page asks.
 */
final readonly class Spend
{
    /** CloudBill resource types billed as part of a machine (registered with the machine's id). */
    private const array MACHINE_PARTS = ['compute.instance' => 'machine', 'network.ip_address' => 'public_ipv4', 'license.os' => 'licence'];

    public function __construct(private CloudBillClient $cloudBill, private Cache $cache) {}

    /**
     * @return array{as_of: string|null, currency: string, total: array{amount: string, currency: string}, other: array{amount: string, currency: string},
     *     resources: list<array{kind: string, id: string, name: string|null, amount: array{amount: string, currency: string}, parts: list<array{part: string, amount: string}>}>}
     */
    public function of(BillingProfile $profile): array
    {
        $account = (string) $profile->cloudbill_billing_account_id;
        /** @var array<string, mixed> $data */
        $data = $this->cache->remember("billing.spend.{$account}", 60, fn (): array => $this->cloudBill->get("billing-accounts/{$account}/unbilled-charges")['data'] ?? []);
        $currency = (string) ($data['currency'] ?? $profile->currency);
        $grouped = [];
        foreach (is_array($data['resources'] ?? null) ? $data['resources'] : [] as $r) {
            if (! is_array($r) || ! is_string($r['external_resource_id'] ?? null)) {
                continue;
            }
            $type = (string) ($r['external_resource_type'] ?? '');
            [$kind, $part] = match (true) {
                isset(self::MACHINE_PARTS[$type]) => ['machine', self::MACHINE_PARTS[$type]],
                $type === 'storage.volume' => ['volume', 'volume'],
                $type === 'network.network' => ['network', 'network'],
                default => ['other', $type],
            };
            $key = "{$kind}:{$r['external_resource_id']}";
            $amount = self::decimal($r['amount']['amount'] ?? null);
            $grouped[$key] ??= ['kind' => $kind, 'id' => $r['external_resource_id'], 'name' => null, 'total' => '0.00', 'parts' => []];
            $grouped[$key]['total'] = bcadd($grouped[$key]['total'], $amount, 2);
            $grouped[$key]['parts'][] = ['part' => $part, 'amount' => bcadd($amount, '0', 2)];
            // A machine is named by its instance; other parts' names describe the part ("… public IPv4").
            if ($part === 'machine' || $part === $kind || $grouped[$key]['name'] === null) {
                $grouped[$key]['name'] = is_string($r['display_name'] ?? null) ? $r['display_name'] : null;
            }
        }
        $resources = array_values(array_map(static fn (array $g): array => ['kind' => $g['kind'], 'id' => $g['id'], 'name' => $g['name'],
            'amount' => ['amount' => $g['total'], 'currency' => $currency], 'parts' => $g['parts']], $grouped));
        usort($resources, static fn (array $a, array $b): int => bccomp($b['amount']['amount'], $a['amount']['amount'], 2));

        return ['as_of' => is_string($data['as_of'] ?? null) ? $data['as_of'] : null, 'currency' => $currency,
            'total' => ['amount' => bcadd(self::decimal($data['total']['amount'] ?? null), '0', 2), 'currency' => $currency],
            'other' => ['amount' => bcadd(self::decimal($data['other']['amount'] ?? null), '0', 2), 'currency' => $currency], 'resources' => $resources];
    }

    /** @return numeric-string */
    private static function decimal(mixed $value): string
    {
        return is_string($value) && is_numeric($value) ? $value : '0';
    }
}
