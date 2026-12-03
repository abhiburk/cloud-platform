<?php

declare(strict_types=1);

namespace App\Filament\Resources\Organizations\Pages;

use App\Filament\Resources\Organizations\OrganizationResource;
use Closure;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Modules\Billing\Domain\BillingProfile;

class ListOrganizations extends ListRecords
{
    protected static string $resource = OrganizationResource::class;

    public function getSubheading(): string
    {
        return 'Every customer account: its people, machines and billing. Open one to see everything about it.';
    }

    /** @return array<string, Tab> quick views (canvas "Organizations list"), counted */
    public function getTabs(): array
    {
        $profiles = static fn (Closure $where): Builder => BillingProfile::query()->select('organization_id')->where($where);
        $views = [
            'setting_up' => ['Setting up', fn (Builder $query) => $query->whereNull('closed_at')->whereNotIn('id', $profiles(fn (Builder $p) => $p->whereNotNull('onboarded_at')))],
            'funds' => ['Waiting for funds', fn (Builder $query) => $query->whereIn('id', $profiles(fn (Builder $p) => $p->whereNotNull('onboarded_at')->where('ready_for_service', false)->where('readiness_reason', 'awaiting_top_up')))],
            'enforced' => ['Restricted or suspended', fn (Builder $query) => $query->whereIn('id', $profiles(fn (Builder $p) => $p->whereNotNull('restricted_at')->orWhereNotNull('suspended_at')))],
            'closing' => ['Closing', fn (Builder $query) => $query->whereNotNull('close_after')->whereNull('closed_at')],
        ];
        $tabs = ['all' => Tab::make('All')];
        foreach ($views as $key => [$label, $scope]) {
            $tabs[$key] = Tab::make($label)->modifyQueryUsing($scope)->badge(fn (): int => $scope(OrganizationResource::getModel()::query())->count());
        }

        return $tabs;
    }
}
