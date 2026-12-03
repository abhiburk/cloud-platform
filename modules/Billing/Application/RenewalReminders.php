<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Billing\Domain\BillingProfile;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Throwable;

/**
 * Daily: tells each organization's billing members which fixed terms renew in the next DAYS days — once per term and
 * period, in one message — with the total, and for a prepaid wallet whether it covers it.
 */
final readonly class RenewalReminders
{
    public const int DAYS = 7;

    public function __construct(private Terms $terms, private Balance $balance, private Notifier $notifier) {}

    public function run(): int
    {
        $sent = 0;
        foreach (BillingProfile::query()->whereNotNull('cloudbill_billing_account_id')->get() as $profile) {
            $organization = Organization::query()->whereKey($profile->organization_id)->whereNull('closed_at')->first();
            if ($organization === null || ! $profile->isSetUp()) {
                continue;
            }
            try {
                $sent += $this->remind($organization, $profile) ? 1 : 0;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $sent;
    }

    private function remind(Organization $organization, BillingProfile $profile): bool
    {
        $until = CarbonImmutable::now()->addDays(self::DAYS);
        $due = [];
        foreach ($this->terms->of($profile) as $group) {
            if (! is_string($group['renews_at']) || CarbonImmutable::parse($group['renews_at'])->greaterThan($until) || ($group['switch']['to'] ?? null) !== null) {
                continue;   // not soon, or switching away at the end of the term
            }
            $items = array_values(array_filter(array_map(static fn (array $p): ?array => is_string($p['subscription_item_id']) && is_string($p['period']['end'] ?? null)
                ? ['subscription_item_id' => $p['subscription_item_id'], 'period_end' => $p['period']['end']] : null, $group['parts'])));
            $new = array_filter($items, static fn (array $i): bool => ! DB::table('term_reminders')->where('subscription_item_id', $i['subscription_item_id'])
                ->where('period_end', $i['period_end'])->exists());
            if ($new !== []) {
                $due[] = [$group, $new];
            }
        }
        if ($due === []) {
            return false;
        }
        $currency = (string) $due[0][0]['next_amount']['currency'];
        $total = '0.00';
        foreach ($due as [$group]) {
            $amount = $group['next_amount']['amount'] ?? null;
            $total = bcadd($total, is_string($amount) && is_numeric($amount) ? $amount : '0', 2);
        }
        $names = array_map(static fn (array $d): string => ($d[0]['name'] ?? 'a resource').' ('.CarbonImmutable::parse($d[0]['renews_at'])->format('j M').')', $due);
        $body = count($due) === 1
            ? "{$names[0]} renews for {$currency} {$total} before tax."
            : count($due).' terms renew in the next '.self::DAYS.' days: '.implode(', ', $names).". {$currency} {$total} in total, before tax.";
        $wallet = $profile->payment_model === 'prepaid' ? ($this->balance->of($profile)['wallet']['available']['amount'] ?? null) : null;
        $short = is_string($wallet) && is_numeric($wallet) && bccomp($wallet, $total, 2) < 0;
        if ($short) {
            $body .= " Your wallet has {$currency} {$wallet}: add funds so they renew.";
        }
        $this->notifier->toMembers($organization, new PortalMessage(Category::Billing, count($due) === 1 ? 'A term renews soon' : count($due).' terms renew soon',
            $body, '/billing/subscriptions?show=renewing', $short ? 'warning' : 'info', $organization->id, template: 'billing.renewal_reminder'), Permission::ViewBilling);
        foreach ($due as [, $items]) {
            foreach ($items as $i) {
                DB::table('term_reminders')->insertOrIgnore([...$i, 'organization_id' => $organization->id, 'sent_at' => now()]);
            }
        }

        return true;
    }
}
