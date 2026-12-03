<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Illuminate\Support\Facades\DB;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;

/**
 * Fixed terms (monthly, yearly) of the organization, from CloudBill's `GET /billing-accounts/{id}/terms`, by resource as
 * the portal knows them: a machine (its instance, IPv4 and licence share its term), a volume, a network. Soonest renewal
 * first, each with what its current term cost and the next one's price, before tax.
 */
final readonly class Terms
{
    public function __construct(private CloudBillClient $cloudBill) {}

    /** @return list<array<string, mixed>> */
    public function of(BillingProfile $profile): array
    {
        $rows = $this->cloudBill->get("billing-accounts/{$profile->cloudbill_billing_account_id}/terms")['data']['data'] ?? [];
        $groups = [];
        /** @var array{open: array<string, string>, committed: array<string, string>} $renews */
        $renews = ['open' => [], 'committed' => []];
        foreach (is_array($rows) ? $rows : [] as $t) {
            if (! is_array($t)) {
                continue;
            }
            $resource = is_array($t['resource'] ?? null) ? $t['resource'] : [];
            $external = is_string($resource['external_id'] ?? null) ? $resource['external_id'] : null;
            [$kind, $external, $part] = $external !== null && is_string($resource['type'] ?? null) ? Spend::owner($resource['type'], $external, inMachine: false) : ['other', $external, null];
            $key = $kind === 'other' || $external === null ? 'item:'.($t['subscription_item_id'] ?? '') : "{$kind}:{$external}";
            $currency = (string) ($t['next_amount']['currency'] ?? $t['charged']['currency'] ?? $profile->currency);
            $groups[$key] ??= ['key' => $key, 'kind' => $kind, 'id' => $kind === 'other' ? null : $external, 'name' => $resource['name'] ?? null, 'project' => null,
                'cycle' => $t['cycle']['code'] ?? null, 'period' => $t['period'] ?? null, 'renews_at' => $t['renews_at'] ?? null, 'ends_at' => $t['ends_at'] ?? null,
                'charged' => ['amount' => '0.00', 'currency' => $currency], 'next_amount' => ['amount' => '0.00', 'currency' => $currency], 'parts' => [], 'switch' => null, 'commitment' => null];
            $groups[$key]['charged']['amount'] = bcadd($groups[$key]['charged']['amount'], self::decimal($t['charged']['amount'] ?? null), 2);
            // A part paid monthly for a year is collected by its instalments: what renews (and when) is the other parts.
            $committed = is_array($t['commitment'] ?? null);
            if (! $committed) {
                $groups[$key]['next_amount']['amount'] = bcadd($groups[$key]['next_amount']['amount'], self::decimal($t['next_amount']['amount'] ?? null), 2);
            }
            // The group renews with its soonest part; a committed part's year end only when nothing else renews.
            $soonest = $committed ? 'committed' : 'open';
            if (is_string($t['renews_at'] ?? null) && (! isset($renews[$soonest][$key]) || $t['renews_at'] < $renews[$soonest][$key])) {
                $renews[$soonest][$key] = $t['renews_at'];
            }
            $groups[$key]['parts'][] = ['part' => $part, 'subscription_item_id' => $t['subscription_item_id'] ?? null, 'cycle' => $t['cycle']['code'] ?? null,
                'renews_at' => $t['renews_at'] ?? null, 'ends_at' => $t['ends_at'] ?? null, 'period' => $t['period'] ?? null,
                'charged' => $t['charged'] ?? null, 'next_amount' => $t['next_amount'] ?? null, 'commitment' => is_array($t['commitment'] ?? null) ? $t['commitment'] : null];
            if (is_array($t['commitment'] ?? null)) {
                $groups[$key]['commitment'] = self::addCommitment($groups[$key]['commitment'], $t['commitment']);
            }
        }
        foreach ($groups as $key => $g) {
            $groups[$key]['renews_at'] = $renews['open'][$key] ?? $renews['committed'][$key] ?? null;
            if (! isset($renews['open'][$key]) && is_array($g['commitment']['total'] ?? null)) {
                $groups[$key]['next_amount'] = $g['commitment']['total'];   // the next year, committed again
            }
        }
        foreach (ResourceDirectory::describe(array_keys($groups)) as $key => $known) {
            if (isset($groups[$key])) {
                $groups[$key]['name'] = $known['name'];
                $groups[$key]['project'] = $known['project'];
            }
        }
        // A billing change scheduled for the end of the term (machines, volumes, networks).
        // shortcut: reads the resource tables directly, as the resource directory does.
        foreach (['machine' => 'machines', 'volume' => 'volumes', 'network' => 'networks'] as $kind => $table) {
            $ids = array_values(array_filter(array_map(static fn (array $g): ?string => $g['kind'] === $kind ? (string) $g['id'] : null, $groups), 'Illuminate\Support\Str::isUuid'));
            foreach ($ids === [] ? [] : DB::table($table)->whereIn('id', $ids)->whereNotNull('billing_switch_to')->get() as $r) {
                if (isset($groups["{$kind}:{$r->id}"])) {
                    $groups["{$kind}:{$r->id}"]['switch'] = ['to' => $r->billing_switch_to, 'paid_monthly' => (bool) ($r->billing_switch_paid_monthly ?? false),
                        'at' => $r->billing_switch_at === null ? null : date('Y-m-d\TH:i:s\Z', (int) strtotime((string) $r->billing_switch_at))];
                }
            }
        }
        $groups = array_values($groups);
        usort($groups, static fn (array $a, array $b): int => ($a['renews_at'] ?? $a['ends_at'] ?? "\u{FFFF}") <=> ($b['renews_at'] ?? $b['ends_at'] ?? "\u{FFFF}"));

        return $groups;
    }

    /**
     * A resource's commitments as one ("Yearly, paid monthly": a machine's instance, IPv4 and licence are each committed):
     * amounts added up, the term, rules and instalment count of its first part.
     *
     * @param  array<string, mixed>|null  $sum
     * @param  array<string, mixed>  $c
     * @return array<string, mixed>
     */
    private static function addCommitment(?array $sum, array $c): array
    {
        $add = static fn (mixed $a, mixed $b): ?array => ! is_array($b) ? (is_array($a) ? $a : null)
            : ['amount' => bcadd(self::decimal(is_array($a) ? ($a['amount'] ?? null) : null), self::decimal($b['amount'] ?? null), 2), 'currency' => (string) ($b['currency'] ?? '')];
        $next = $c['installments']['next'] ?? null;
        if ($sum === null) {
            return ['term' => $c['term'] ?? null, 'collection' => $c['collection'] ?? null, 'auto_renew' => (bool) ($c['auto_renew'] ?? false),
                'downgrade' => $c['downgrade'] ?? null, 'early_termination' => $c['early_termination'] ?? null,
                'total' => $add(null, $c['total'] ?? null), 'early_termination_fee_now' => $add(null, $c['early_termination_fee_now'] ?? null),
                'installments' => ['count' => (int) ($c['installments']['count'] ?? 0), 'invoiced' => (int) ($c['installments']['invoiced'] ?? 0),
                    'next' => is_array($next) ? ['due_at' => $next['due_at'] ?? null, 'amount' => $add(null, $next['amount'] ?? null)] : null]];
        }
        $sum['total'] = $add($sum['total'], $c['total'] ?? null);
        $sum['early_termination_fee_now'] = $add($sum['early_termination_fee_now'], $c['early_termination_fee_now'] ?? null);
        if (is_array($next)) {
            $sum['installments']['next'] = ['due_at' => $sum['installments']['next']['due_at'] ?? $next['due_at'] ?? null, 'amount' => $add($sum['installments']['next']['amount'] ?? null, $next['amount'] ?? null)];
        }

        return $sum;
    }

    /** @return numeric-string */
    private static function decimal(mixed $value): string
    {
        return is_string($value) && is_numeric($value) ? $value : '0';
    }
}
