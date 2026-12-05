<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\KubernetesVersionResource;
use App\Filament\Resources\Concerns\DescribedList;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Modules\Kubernetes\Application\KubernetesVersions;

class ManageKubernetesVersions extends ManageRecords
{
    use DescribedList;

    protected static string $resource = KubernetesVersionResource::class;

    protected function getHeaderActions(): array
    {
        return [Action::make('sync')->label('Sync from the clouds')->icon('heroicon-o-arrow-path')->color('gray')
            ->action(function (): void {
                $count = app(KubernetesVersions::class)->syncAll();
                Notification::make()->success()->title("{$count} version(s) in the clouds")->body('New versions arrive not offered: switch on the ones customers can use.')->send();
            })];
    }
}
