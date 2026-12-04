<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\SizeResource;
use App\Filament\Resources\DetailRecordPage;
use App\Filament\Support\ProductAvailability;
use App\Filament\Support\PublishCatalog;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use LogicException;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Size;
use Modules\Compute\Domain\Machine;

/** One compute plan (CloudBill's detail layout): its specs and price, then the compute offering it uses in each region. */
class ViewSize extends DetailRecordPage
{
    protected static string $resource = SizeResource::class;

    public function getTitle(): string
    {
        return $this->plan()->name;
    }

    protected function summary(): array
    {
        $p = $this->plan();
        $regions = ProductOffering::query()->where('product_type', ProductOffering::PLAN)->where('product_id', $p->id)->count();

        return [
            'icon' => 'heroicon-o-cpu-chip',
            'chips' => [[$p->tier?->label() ?? 'No tier', null], [$p->is_enabled ? 'Offered' : 'Hidden', $p->is_enabled ? 'success' : null],
                [$regions === 0 ? 'In no region yet' : "In {$regions} region".($regions === 1 ? '' : 's'), $regions === 0 ? 'warning' : null]],
            'description' => 'Customers see it in a region only where it has a compute offering below, the region is offered, and it has a price.',
            'stats' => [
                [$p->cpu, 'vCPU'], [rtrim(rtrim(number_format($p->memory_mb / 1024, 1), '0'), '.').' GB', 'Memory'],
                [$p->disk_gb > 0 ? $p->disk_gb.' GB' : 'Chosen', 'Boot disk'], [Machine::query()->where('size_id', $p->id)->whereNull('destroyed_at')->count(), 'Machines on it'],
            ],
            'details' => [
                ['Code', $p->code],
                ['CloudBill price', $p->cloudbill_offering === null ? 'No price yet' : $p->cloudbill_offering.' per '.$p->price_unit],
                ['Fixed term', (string) ($p->term_offering ?? 'Hourly only')],
                ['Included traffic', $p->included_traffic_gb === null ? 'None' : $p->included_traffic_gb.' GB a month'],
            ],
        ];
    }

    protected function sections(): array
    {
        return [['scope' => 'plan.regions', 'title' => 'Availability by region', 'icon' => 'heroicon-o-globe-asia-australia',
            'description' => 'The compute offering this plan uses in each region\'s cloud. Deploying and resizing use it.']];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('suggest')->label('Suggest matches')->icon('heroicon-o-sparkles')->color('gray')
                ->modalDescription('In each region without one, uses the compute offering with the same vCPU, memory and boot disk, if the cloud has exactly one.')->requiresConfirmation()
                ->action(function (): void {
                    $n = ProductAvailability::plan($this->plan())->suggest();
                    Notification::make()->success()->title($n === 0 ? 'No new matches' : "Matched in {$n} region(s)")->send();
                }),
            EditAction::make()->after(fn () => PublishCatalog::soon())->icon('heroicon-o-pencil-square')
                ->mutateRecordDataUsing(fn (array $data, Size $record): array => [...$data, 'price' => $record->priceReference()?->key()])
                ->mutateDataUsing(fn (array $data): array => SizeResource::fromForm($data)),
        ];
    }

    private function plan(): Size
    {
        $record = $this->getRecord();

        return $record instanceof Size ? $record->loadMissing('tier.category') : throw new LogicException('Not a plan.');
    }
}
