<?php

declare(strict_types=1);

namespace App\Filament\Resources\Organizations;

use App\Filament\Support\CloudBillLinks;
use App\Filament\Support\Money;
use Carbon\CarbonImmutable;
use Modules\Billing\Application\Balance;
use Modules\Billing\Application\Invoices;
use Modules\Billing\Application\Spend;
use Modules\Billing\Application\Subscriptions;
use Modules\Billing\Domain\BillingProfile;
use Throwable;

/**
 * What the Organization page's Billing tab shows, read from CloudBill once per request (canvas "Organization detail").
 * A part CloudBill cannot answer is null, and the tab says so; nothing is invented.
 */
final class BillingSnapshot
{
    /** @var array<string, self> */
    private static array $loaded = [];

    /**
     * @param  array<string, mixed>|null  $balance
     * @param  list<array<string, mixed>>|null  $invoices
     * @param  list<array<string, mixed>>|null  $subscriptions
     * @param  array{amount: string, currency: string}|null  $spend
     */
    private function __construct(public readonly ?BillingProfile $profile, public readonly ?array $balance, public readonly ?array $invoices,
        public readonly ?array $subscriptions, public readonly ?array $spend, public readonly CarbonImmutable $at) {}

    public static function of(string $organizationId): self
    {
        if (isset(self::$loaded[$organizationId])) {
            return self::$loaded[$organizationId];
        }
        $profile = BillingProfile::query()->where('organization_id', $organizationId)->first();
        if ($profile === null || $profile->cloudbill_billing_account_id === null) {
            return self::$loaded[$organizationId] = new self($profile, null, null, null, null, CarbonImmutable::now());
        }
        $try = static function (callable $read): mixed {
            try {
                return $read();
            } catch (Throwable $exception) {
                report($exception);

                return null;
            }
        };

        return self::$loaded[$organizationId] = new self($profile,
            $try(fn (): array => app(Balance::class)->of($profile)),
            $try(fn (): array => app(Invoices::class)->list($profile, limit: 6)['data']),
            $try(fn (): array => array_values(array_filter(app(Subscriptions::class)->of($profile), static fn (array $s): bool => ($s['ended_at'] ?? null) === null))),
            $try(fn (): array => app(Spend::class)->of($profile)['total']),
            CarbonImmutable::now());
    }

    public function isSetUp(): bool
    {
        return $this->profile?->cloudbill_billing_account_id !== null;
    }

    public function walletLabel(): string
    {
        return ($this->balance['payment_model'] ?? null) === 'postpaid' ? 'Credit left' : 'Wallet';
    }

    public function walletValue(): string
    {
        $b = $this->balance;
        if ($b === null) {
            return $this->isSetUp() ? 'Not available' : 'Billing not set up';
        }

        return Money::of(($b['payment_model'] ?? null) === 'postpaid' ? ($b['credit']['available'] ?? null) : ($b['wallet']['available'] ?? null)) ?? '—';
    }

    public function walletHint(): string
    {
        $b = $this->balance;

        return match (true) {
            $b === null => '',
            ($b['payment_model'] ?? null) === 'postpaid' => 'Limit '.(Money::of($b['credit']['limit'] ?? null) ?? '—').' · used '.(Money::of($b['credit']['used'] ?? null) ?? '—'),
            ($b['level'] ?? null) === 'critical' => 'Below the minimum '.(Money::of($b['wallet']['minimum_balance'] ?? null) ?? '').' · nothing new can be created',
            ($b['level'] ?? null) === 'low' => 'Low · alert below '.(Money::of($b['wallet']['low_balance_threshold'] ?? null) ?? '—'),
            default => 'Minimum '.(Money::of($b['wallet']['minimum_balance'] ?? null) ?? '—'),
        };
    }

    public function trialValue(): string
    {
        return Money::of($this->balance['trial'] ?? null) ?? 'None left';
    }

    public function spendValue(): string
    {
        return Money::of($this->spend) ?? ($this->isSetUp() ? 'Not available' : '—');
    }

    public function collections(): string
    {
        $p = $this->profile;

        return match (true) {
            $p === null || ! $this->isSetUp() => '—',
            $p->suspended_at !== null => 'Suspended',
            $p->restricted_at !== null => 'Restricted',
            default => 'No action',
        };
    }

    /** @return list<array<string, string>> */
    public function invoiceRows(): array
    {
        return array_map(static fn (array $i): array => [
            'number' => (string) ($i['number'] ?? 'Draft'),
            'kind' => match ($i['kind'] ?? null) {
                'prepayment' => 'Top-up', 'installment' => 'Instalment', 'statement' => 'Usage statement', default => 'Invoice'
            },
            'date' => is_string($i['issue_date'] ?? null) ? CarbonImmutable::parse($i['issue_date'])->format('j M Y') : '—',
            'total' => Money::of($i['total'] ?? null) ?? '—',
            'status' => str_replace('_', ' ', (string) ($i['status'] ?? '')),
            'url' => CloudBillLinks::invoice(is_string($i['id'] ?? null) ? $i['id'] : null),
        ], $this->invoices ?? []);
    }

    /** @return list<array<string, string>> */
    public function subscriptionRows(): array
    {
        return array_map(static fn (array $s): array => [
            'name' => (string) ($s['name'] ?? ''),
            'kind' => ucfirst((string) ($s['kind'] ?? '')),
            'billing' => match ((string) ($s['billing'] ?? '')) {
                'hourly' => 'Hourly', 'monthly' => 'Monthly', 'annual' => ($s['paid_monthly'] ?? false) ? 'Yearly, paid monthly' : 'Yearly', default => ucfirst((string) ($s['billing'] ?? ''))
            },
            'so_far' => Money::of(is_array($s['so_far'] ?? null) ? $s['so_far'] : null) ?? '—',
        ], $this->subscriptions ?? []);
    }
}
