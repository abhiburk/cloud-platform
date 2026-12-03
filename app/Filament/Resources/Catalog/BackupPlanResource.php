<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog;

use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\ProductOffering;

/** Backup plans (docs/ADMIN_PLAN.md S3d): Daily, Weekly… priced per GB, each mapped per region to a backup offering. */
class BackupPlanResource extends StorageClassResource
{
    public const string KIND = Extra::BACKUP_PLAN;

    public const string PRODUCT_TYPE = ProductOffering::BACKUP_PLAN;

    protected const array EXAMPLES = ['name' => 'Daily, kept 7 days', 'summary' => 'A backup of the whole machine every night, the last 7 kept', 'sort' => 'Smaller first.'];

    protected static string|\UnitEnum|null $navigationGroup = 'Products';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static ?string $navigationLabel = 'Backup plans';

    protected static ?string $modelLabel = 'backup plan';

    protected static ?string $pluralModelLabel = 'Backup plans';

    protected static ?int $navigationSort = 4;

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Machine backup plans customers choose (Daily, Weekly…), priced per GB. Open a plan to choose the backup offering it uses in each region.';

    public static function getPages(): array
    {
        return ['index' => Pages\ManageBackupPlans::route('/'), 'view' => Pages\ViewBackupPlan::route('/{record}')];
    }
}
