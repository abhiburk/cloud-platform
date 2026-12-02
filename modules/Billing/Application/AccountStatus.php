<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Illuminate\Support\Facades\Cache;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Throwable;

/**
 * Whether CloudBill's enforcement touches the organization, for the banner every page shows: closing (terminate
 * requested), suspended, restricted, at risk (an open case with a restriction ahead) or active.
 *
 * What is imposed is the portal's own state (set when it carried the request out). What is ahead comes from CloudBill's
 * open cases, cached for a minute and forgotten whenever a request is carried out. CloudBill unreachable: what is
 * imposed is still shown, nothing ahead.
 */
final readonly class AccountStatus
{
    private const array SEVERITY = ['active' => 0, 'at_risk' => 0, 'restrict' => 1, 'restricted' => 1, 'suspend' => 2, 'suspended' => 2, 'terminate' => 3, 'closing' => 3];

    public function __construct(private CloudBillClient $cloudBill) {}

    public static function forget(string $billingAccountId): void
    {
        Cache::forget("billing.enforcement-cases.{$billingAccountId}");
    }

    /** @return array{state: string, reason: string|null, since: string|null, next: array{action: string, at: string}|null} */
    public function of(BillingProfile $profile): array
    {
        $cases = $profile->isSetUp() ? $this->cases((string) $profile->cloudbill_billing_account_id) : [];
        // The case with the soonest restriction ahead; otherwise the oldest.
        usort($cases, static fn (array $a, array $b): int => [$a['next']['at'] ?? '9999', $a['since']] <=> [$b['next']['at'] ?? '9999', $b['since']]);
        $case = $cases[0] ?? null;
        $state = match (true) {
            $profile->terminate_requested_at !== null => 'closing',
            $profile->suspended_at !== null => 'suspended',
            $profile->restricted_at !== null => 'restricted',
            $case !== null && $case['next'] !== null => 'at_risk',
            default => 'active',
        };
        $imposed = in_array($state, ['closing', 'suspended', 'restricted'], true);

        return [
            'state' => $state,
            'reason' => $imposed ? ($profile->enforcement_reason ?? $case['trigger'] ?? null) : ($state === 'at_risk' ? $case['trigger'] : null),
            'since' => $case['since'] ?? null,
            // What comes next only when it is worse than now (a suspension ahead of a restriction, not another restriction).
            'next' => isset($case['next']) && self::SEVERITY[$case['next']['action']] > self::SEVERITY[$state] ? $case['next'] : null,
        ];
    }

    /** @return list<array{trigger: string, since: string, next: array{action: string, at: string}|null}> */
    private function cases(string $account): array
    {
        try {
            return Cache::remember("billing.enforcement-cases.{$account}", 60, function () use ($account): array {
                $state = $this->cloudBill->get("enforcement/accounts/{$account}")['data'] ?? [];
                $cases = [];
                foreach (is_array($state['open_cases'] ?? null) ? $state['open_cases'] : [] as $c) {
                    if (is_array($c) && is_string($c['trigger'] ?? null) && is_string($c['condition_started_at'] ?? null)) {
                        $next = $c['next_restriction'] ?? null;
                        $cases[] = ['trigger' => $c['trigger'], 'since' => $c['condition_started_at'],
                            'next' => is_array($next) && is_string($next['action'] ?? null) && is_string($next['at'] ?? null) ? ['action' => $next['action'], 'at' => $next['at']] : null];
                    }
                }

                return $cases;
            });
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }
    }
}
