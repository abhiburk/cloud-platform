<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\VolumePlanResource;
use App\Filament\Resources\DetailRecordPage;
use App\Filament\Support\ProductAvailability;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use LogicException;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\VolumePlan;
use Modules\Storage\Domain\Volume;

/** One volume plan: its class and size, then the fixed-size disk offering it uses in each region. */
class ViewVolumePlan extends DetailRecordPage
{
    protected static string $resource = VolumePlanResource::class;

    public function getTitle(): string
    {
        return $this->plan()->name;
    }

    protected function summary(): array
    {
        $p = $this->plan();
        $regions = ProductOffering::query()->where('product_type', ProductOffering::VOLUME_PLAN)->where('product_id', $p->id)->count();

        return [
            'icon' => 'heroicon-o-squares-2x2',
            'chips' => [[$p->is_enabled ? 'Offered' : 'Hidden', $p->is_enabled ? 'success' : null],
                [$regions === 0 ? 'In no region yet' : "In {$regions} region".($regions === 1 ? '' : 's'), $regions === 0 ? 'warning' : null]],
            'description' => 'Customers see it in a region where it has a fixed-size disk offering below and its storage class is sold.',
            'stats' => [[Volume::query()->where('volume_plan_id', $p->id)->whereNotIn('status', ['deleted', 'failed'])->count(), 'Volumes'], [number_format($p->size_gb).' GB', 'Size'], [$regions, 'Regions']],
            'details' => [['Storage class', $p->storageClass->name], ['Price', 'The storage class\'s, per GB']],
        ];
    }

    protected function sections(): array
    {
        return [['scope' => 'volume_plan.regions', 'title' => 'Availability by region', 'icon' => 'heroicon-o-globe-asia-australia',
            'description' => 'The fixed-size disk offering ('.number_format($this->plan()->size_gb).' GB) volumes on this plan are created with in each region\'s cloud.']];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('suggest')->label('Suggest matches')->icon('heroicon-o-sparkles')->color('gray')->requiresConfirmation()
                ->modalDescription('In each region without one, uses the fixed-size disk offering of this size, if the cloud has exactly one.')
                ->action(function (): void {
                    $n = ProductAvailability::volumePlan($this->plan())->suggest();
                    Notification::make()->success()->title($n === 0 ? 'No new matches' : "Matched in {$n} region(s)")->send();
                }),
            EditAction::make()->icon('heroicon-o-pencil-square'),
        ];
    }

    private function plan(): VolumePlan
    {
        $record = $this->getRecord();

        return $record instanceof VolumePlan ? $record->loadMissing('storageClass') : throw new LogicException('Not a volume plan.');
    }
}
