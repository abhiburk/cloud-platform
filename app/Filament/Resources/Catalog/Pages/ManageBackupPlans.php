<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\BackupPlanResource;
use App\Filament\Resources\Catalog\SizeResource;
use App\Filament\Resources\Concerns\DescribedList;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Modules\Catalog\Domain\Extra;

class ManageBackupPlans extends ManageRecords
{
    use DescribedList;

    protected static string $resource = BackupPlanResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New backup plan')
            ->mutateDataUsing(fn (array $data): array => [...SizeResource::fromForm($data), 'kind' => Extra::BACKUP_PLAN, 'quantity_basis' => 'gb'])];
    }
}
