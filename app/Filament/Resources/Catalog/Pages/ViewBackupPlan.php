<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\BackupPlanResource;
use App\Filament\Resources\Catalog\SizeResource;
use App\Filament\Resources\DetailRecordPage;
use App\Filament\Support\ProductAvailability;
use App\Filament\Support\PublishCatalog;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use LogicException;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\ProductOffering;

/** One backup plan (CloudBill's detail layout): its prices, then the backup offering it uses in each region. */
class ViewBackupPlan extends DetailRecordPage
{
    protected static string $resource = BackupPlanResource::class;

    public function getTitle(): string
    {
        return $this->plan()->name;
    }

    protected function summary(): array
    {
        $p = $this->plan();
        $regions = ProductOffering::query()->where('product_type', ProductOffering::BACKUP_PLAN)->where('product_id', $p->id)->count();

        return [
            'icon' => 'heroicon-o-archive-box',
            'chips' => [[$p->is_enabled ? 'Offered' : 'Hidden', $p->is_enabled ? 'success' : null],
                [$regions === 0 ? 'In no region yet' : "In {$regions} region".($regions === 1 ? '' : 's'), $regions === 0 ? 'warning' : null]],
            'description' => (string) ($p->description ?? 'Customers can choose it in a region only where it has a backup offering below and a price.'),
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
        return [['scope' => 'backup_plan.regions', 'title' => 'Availability by region', 'icon' => 'heroicon-o-globe-asia-australia',
            'description' => 'The backup offering of each region\'s cloud that machines on this plan are assigned to.']];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('suggest')->label('Suggest matches')->icon('heroicon-o-sparkles')->color('gray')->requiresConfirmation()
                ->modalDescription('In each region without one, uses the backup offering whose name or description mentions this plan (e.g. "daily"), if there is exactly one.')
                ->action(function (): void {
                    $n = ProductAvailability::backupPlan($this->plan())->suggest();
                    Notification::make()->success()->title($n === 0 ? 'No new matches' : "Matched in {$n} region(s)")->send();
                }),
            EditAction::make()->after(fn () => PublishCatalog::soon())->icon('heroicon-o-pencil-square')
                ->mutateRecordDataUsing(fn (array $data, Extra $record): array => [...$data, 'price' => $record->priceReference()?->key()])
                ->mutateDataUsing(fn (array $data): array => SizeResource::fromForm($data)),
        ];
    }

    private function plan(): Extra
    {
        $record = $this->getRecord();

        return $record instanceof Extra && $record->kind === Extra::BACKUP_PLAN ? $record : throw new LogicException('Not a backup plan.');
    }
}
