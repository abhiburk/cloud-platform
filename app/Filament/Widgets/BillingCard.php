<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Resources\Organizations\OrganizationResource;
use App\Filament\Support\CloudBillLinks;
use Modules\Billing\Domain\BillingProfile;

/**
 * Billing as CloudBill last told us (readiness and enforcement webhooks). Collected and overdue totals need a CloudBill
 * summary endpoint and come with A3 (docs/ADMIN_PLAN.md §6).
 */
class BillingCard extends GlanceCard
{
    protected static ?int $sort = 4;

    protected function card(): array
    {
        $profiles = BillingProfile::query();

        return ['heading' => 'Billing', 'description' => null, 'link' => ['label' => 'Open CloudBill', 'url' => CloudBillLinks::home(), 'external' => true],
            'rows' => [
                ['label' => 'Wallets below the minimum', 'value' => (string) (clone $profiles)->whereNotNull('onboarded_at')->where('readiness_reason', 'awaiting_top_up')->count(), 'url' => OrganizationResource::getUrl('index')],
                ['label' => 'Setting up billing', 'value' => (string) (clone $profiles)->whereNull('onboarded_at')->count()],
                ['label' => 'Restricted', 'value' => (string) (clone $profiles)->whereNotNull('restricted_at')->whereNull('suspended_at')->count()],
                ['label' => 'Suspended', 'value' => (string) (clone $profiles)->whereNotNull('suspended_at')->count()],
            ], 'note' => 'As CloudBill last reported (readiness and collections). Totals come with the CloudBill summary.'];
    }
}
