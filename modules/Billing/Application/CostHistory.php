<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;

/**
 * What the organization spent each month, before tax, by kind (compute, storage, network, licences, other) and by
 * project: from its invoices and usage statements (never top-ups, which only fund the wallet), plus the current month so
 * far (CloudBill's estimate). A finalised invoice never changes, so each is read once and kept.
 */
final readonly class CostHistory
{
    public const int MONTHS = 12;

    public const array KINDS = ['compute', 'storage', 'network', 'licences', 'services', 'other'];

    public function __construct(private CloudBillClient $cloudBill, private Cache $cache, private Spend $spend, private Invoices $invoices) {}

    /** @return array{currency: string, timezone: string, months: list<array<string, mixed>>} */
    public function of(BillingProfile $profile): array
    {
        $account = (string) $profile->cloudbill_billing_account_id;
        $timezone = $this->invoices->timezone($profile);
        $now = CarbonImmutable::now($timezone);
        $first = $now->startOfMonth()->subMonths(self::MONTHS - 1);
        $months = [];
        for ($m = $first; $m <= $now; $m = $m->addMonth()) {
            $months[$m->format('Y-m')] = ['month' => $m->format('Y-m'), 'estimate' => false, 'total' => '0.00', 'kinds' => array_fill_keys(self::KINDS, '0.00'), 'projects' => []];
        }
        $page = $this->cloudBill->get('invoices', ['billing_account_id' => $account, 'sort' => '-id', 'limit' => 100])['data'] ?? [];
        $resources = [];
        $lines = [];
        foreach (is_array($page) ? $page : [] as $i) {
            if (! is_array($i) || ($i['billing_account_id'] ?? null) !== $account || in_array($i['status'] ?? 'draft', ['draft', 'void'], true) || ($i['kind'] ?? null) === 'prepayment') {
                continue;
            }
            $start = is_string($i['period']['start'] ?? null) ? CarbonImmutable::parse($i['period']['start'])->setTimezone($timezone) : null;
            $month = $start?->format('Y-m');
            if ($month === null || ! isset($months[$month])) {
                continue;
            }
            $detail = $this->cache->remember("billing.invoice.{$i['id']}.".($i['version'] ?? 0), 86400, fn (): array => $this->cloudBill->get("invoices/{$i['id']}")['data'] ?? []);
            foreach (is_array($detail['items'] ?? null) ? $detail['items'] : [] as $item) {
                $resource = is_array($item['resource'] ?? null) ? $item['resource'] : [];
                [$kind, $id, $part] = is_string($resource['type'] ?? null) && is_string($resource['external_id'] ?? null) ? Spend::owner($resource['type'], $resource['external_id']) : ['other', '', null];
                $key = $kind === 'other' ? null : "{$kind}:{$id}";
                $net = bcsub(self::decimal($item['amount'] ?? null), self::decimal($item['discount_amount'] ?? null), 2);
                $lines[] = [$month, self::category($kind, $part), $key, $net];
                if ($key !== null) {
                    $resources[$key] = true;
                }
            }
        }
        // This month so far: CloudBill's estimate since the last invoice (shown as such).
        $current = $now->format('Y-m');
        if (isset($months[$current])) {
            $months[$current]['estimate'] = true;
        }
        foreach ($this->spend->of($profile)['resources'] as $r) {
            $key = $r['kind'] === 'other' ? null : "{$r['kind']}:{$r['id']}";
            foreach ($r['parts'] as $p) {
                $lines[] = [$current, self::category($r['kind'], $p['part']), $key, self::decimal($p['amount'])];
            }
            if ($key !== null) {
                $resources[$key] = true;
            }
        }
        $known = ResourceDirectory::describe(array_keys($resources));
        foreach ($lines as [$month, $category, $key, $net]) {
            if (! isset($months[$month])) {
                continue;
            }
            $months[$month]['total'] = bcadd($months[$month]['total'], $net, 2);
            $months[$month]['kinds'][$category] = bcadd($months[$month]['kinds'][$category], $net, 2);
            $project = $key === null ? null : ($known[$key]['project'] ?? null);
            $pid = $project['id'] ?? 'none';
            $months[$month]['projects'][$pid] ??= ['id' => $project['id'] ?? null, 'name' => $project['name'] ?? null, 'amount' => '0.00'];
            $months[$month]['projects'][$pid]['amount'] = bcadd($months[$month]['projects'][$pid]['amount'], $net, 2);
        }
        foreach ($months as &$month) {
            $projects = array_values($month['projects']);
            usort($projects, static fn (array $a, array $b): int => bccomp($b['amount'], $a['amount'], 2));
            $month['projects'] = $projects;
        }
        unset($month);

        return ['currency' => (string) $profile->currency, 'timezone' => $timezone, 'months' => array_values($months)];
    }

    /** compute (the machine itself), storage (volumes and boot disks), network (networks and IPv4), licences, other. */
    private static function category(string $kind, ?string $part): string
    {
        return match (true) {
            $part === 'licence' => 'licences',
            str_starts_with((string) $part, 'addon'), $kind === 'service' => 'services',
            $part === 'public_ipv4', $kind === 'network' => 'network',
            $kind === 'volume' => 'storage',
            $kind === 'machine' => 'compute',
            default => 'other',
        };
    }

    /** @return numeric-string */
    private static function decimal(mixed $value): string
    {
        return is_string($value) && is_numeric($value) ? bcadd($value, '0', 2) : '0.00';
    }
}
