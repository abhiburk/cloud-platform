<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\NetworkOfferingResource;
use App\Filament\Resources\Catalog\SizeResource;
use App\Filament\Resources\DetailRecordPage;
use App\Filament\Support\ProductAvailability;
use App\Filament\Support\PublishCatalog;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use LogicException;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\ProductOffering;

/** One network type (CloudBill's detail layout): its prices, then the network offering it uses in each region. */
class ViewNetworkOffering extends DetailRecordPage
{
    protected static string $resource = NetworkOfferingResource::class;

    public function getTitle(): string
    {
        return $this->plan()->name;
    }

    protected function summary(): array
    {
        $p = $this->plan();
        $regions = ProductOffering::query()->where('product_type', ProductOffering::NETWORK_TYPE)->where('product_id', $p->id)->count();

        return [
            'icon' => 'heroicon-o-share',
            'chips' => [[$p->is_enabled ? 'Offered' : 'Hidden', $p->is_enabled ? 'success' : null],
                [$regions === 0 ? 'In no region yet' : "In {$regions} region".($regions === 1 ? '' : 's'), $regions === 0 ? 'warning' : null]],
            'description' => (string) ($p->description ?? 'Customers can choose it in a region only where it has a network offering below and a price.'),
            'stats' => [[$regions, 'Regions']],
            'details' => [
                ['Code', $p->code],
                ['Hourly price', $p->cloudbill_offering === null ? 'No price yet' : $p->cloudbill_offering.' per '.$p->price_unit],
                ['Fixed term', (string) ($p->term_offering ?? 'Hourly only')],
            ],
        ];
    }

    protected function sections(): array
    {
        return [['scope' => 'network_type.regions', 'title' => 'Availability by region', 'icon' => 'heroicon-o-globe-asia-australia',
            'description' => 'The isolated network offering of each region\'s cloud that networks of this type are created with.']];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('suggest')->label('Suggest matches')->icon('heroicon-o-sparkles')->color('gray')->requiresConfirmation()
                ->modalDescription('In each region without one, uses the zone\'s isolated network offering of the same name, if there is exactly one.')
                ->action(function (): void {
                    $n = ProductAvailability::networkType($this->plan())->suggest();
                    Notification::make()->success()->title($n === 0 ? 'No new matches' : "Matched in {$n} region(s)")->send();
                }),
            EditAction::make()->after(fn () => PublishCatalog::soon())->icon('heroicon-o-pencil-square')
                ->mutateRecordDataUsing(fn (array $data, NetworkOffering $record): array => [...$data, 'price' => $record->priceReference()?->key()])
                ->mutateDataUsing(fn (array $data): array => SizeResource::fromForm($data)),
        ];
    }

    private function plan(): NetworkOffering
    {
        $record = $this->getRecord();

        return $record instanceof NetworkOffering ? $record : throw new LogicException('Not a network type.');
    }
}
