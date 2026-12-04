<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\SizeResource;
use App\Filament\Resources\Catalog\StorageClassResource;
use App\Filament\Resources\DetailRecordPage;
use App\Filament\Support\ProductAvailability;
use App\Filament\Support\PublishCatalog;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use LogicException;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Storage\Domain\Volume;

/** One storage class (CloudBill's detail layout): its prices, then the disk offering it uses in each region. */
class ViewStorageClass extends DetailRecordPage
{
    protected static string $resource = StorageClassResource::class;

    public function getTitle(): string
    {
        return $this->storageClass()->name;
    }

    protected function summary(): array
    {
        $c = $this->storageClass();
        $regions = ProductOffering::query()->where('product_type', ProductOffering::STORAGE_CLASS)->where('product_id', $c->id)->count();
        $volumes = Volume::query()->where('storage_class_id', $c->id)->whereNotIn('status', ['deleted', 'failed']);

        return [
            'icon' => 'heroicon-o-circle-stack',
            'chips' => [[$c->is_enabled ? 'Offered' : 'Hidden', $c->is_enabled ? 'success' : null],
                [$regions === 0 ? 'In no region yet' : "In {$regions} region".($regions === 1 ? '' : 's'), $regions === 0 ? 'warning' : null]],
            'description' => (string) ($c->description ?? 'Customers see it in a region only where it has a disk offering below, the region is offered, and it has a price.'),
            'stats' => [[(clone $volumes)->count(), 'Volumes'], [number_format((int) (clone $volumes)->sum('size_gb')).' GB', 'Sold'], [$regions, 'Regions']],
            'details' => [
                ['Code', $c->code],
                ['Hourly price', $c->cloudbill_offering === null ? 'No price yet' : $c->cloudbill_offering.' per '.$c->price_unit],
                ['Fixed term', (string) ($c->term_offering ?? 'Hourly only')],
            ],
        ];
    }

    protected function sections(): array
    {
        return [['scope' => 'storage_class.regions', 'title' => 'Availability by region', 'icon' => 'heroicon-o-globe-asia-australia',
            'description' => 'The custom-size disk offering volumes of this class are created with in each region\'s cloud.']];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('suggest')->label('Suggest matches')->icon('heroicon-o-sparkles')->color('gray')->requiresConfirmation()
                ->modalDescription('In each region without one, uses the custom-size disk offering whose name or storage tags mention this class (e.g. "ssd"), if the cloud has exactly one.')
                ->action(function (): void {
                    $n = ProductAvailability::storageClass($this->storageClass())->suggest();
                    Notification::make()->success()->title($n === 0 ? 'No new matches' : "Matched in {$n} region(s)")->send();
                }),
            EditAction::make()->after(fn () => PublishCatalog::soon())->icon('heroicon-o-pencil-square')
                ->mutateRecordDataUsing(fn (array $data, Extra $record): array => [...$data, 'price' => $record->priceReference()?->key()])
                ->mutateDataUsing(fn (array $data): array => SizeResource::fromForm($data)),
        ];
    }

    private function storageClass(): Extra
    {
        $record = $this->getRecord();

        return $record instanceof Extra && $record->kind === Extra::VOLUME ? $record : throw new LogicException('Not a storage class.');
    }
}
