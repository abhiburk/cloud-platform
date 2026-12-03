<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Resources\Organizations\OrganizationResource;
use App\Filament\Support\CloudBillLinks;
use App\Filament\Support\Money;
use Modules\Billing\Application\StaffAccess;
use Modules\Billing\Domain\BillingProfile;

/**
 * Billing at a glance: CloudBill's totals (collected this month, overdue; CloudBill ADR-0063) and what its readiness and
 * enforcement webhooks last told us.
 */
class BillingCard extends GlanceCard
{
    use Concerns\DashboardSpan;

    protected static function row(): array
    {
        return [BillingCard::class, RegionsCard::class, CloudHealthCard::class];
    }

    /** Only for staff whose role sees Billing (docs/ADMIN_PLAN.md §7.3). */
    public static function canView(): bool
    {
        return auth('staff')->user()?->role->sees('Billing') ?? false;
    }

    protected static ?int $sort = 4;

    protected function card(): array
    {
        $profiles = BillingProfile::query();
        // The currency most accounts use (CloudBill never adds currencies together).
        $currency = (string) (BillingProfile::query()->whereNotNull('currency')->selectRaw('currency, count(*) as n')->groupBy('currency')->orderByDesc('n')->value('currency') ?? 'INR');
        $totals = app(StaffAccess::class)->summary($currency);
        $money = static fn (?string $amount): string => $amount === null ? '—' : Money::format($amount, $currency);

        return ['icon' => 'heroicon-o-banknotes', 'heading' => 'Billing', 'description' => null, 'link' => ['label' => 'Open CloudBill', 'url' => CloudBillLinks::home(), 'external' => true],
            'rows' => [
                ['label' => 'Collected this month', 'value' => $money($totals['collected'] ?? null), 'url' => CloudBillLinks::home(), 'external' => true],
                ['label' => 'Overdue', 'hint' => $totals === null ? null : $totals['overdue_invoices'].' invoice(s) · '.$money($totals['receivables']).' open in all',
                    'value' => $money($totals['overdue'] ?? null), 'url' => CloudBillLinks::invoice(null), 'external' => true],
                ['label' => 'Wallets below the minimum', 'value' => (string) (clone $profiles)->whereNotNull('onboarded_at')->where('readiness_reason', 'awaiting_top_up')->count(), 'url' => OrganizationResource::getUrl('index', ['activeTab' => 'funds'])],
                ['label' => 'Restricted or suspended', 'value' => (string) (clone $profiles)->where(fn ($q) => $q->whereNotNull('restricted_at')->orWhereNotNull('suspended_at'))->count(), 'url' => OrganizationResource::getUrl('index', ['activeTab' => 'enforced'])],
            ], 'note' => $totals === null ? 'CloudBill could not be reached for totals.' : "In {$currency}, from CloudBill."];
    }
}
